<?php

namespace App\Services;

use App\Models\Compromiso;
use App\Models\Deuda;
use App\Models\EstadoCuentaItem;
use App\Models\MovimientoTarjeta;
use App\Models\TarjetaCredito;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Compras de tarjeta en cuotas vistas como un plan: el total, lo pagado, lo que falta y cada cuota con su corte.
 *
 *  - Una cuota está "pagada" cuando su estado de cuenta ya se pagó, "facturada" si entró en un corte que aún se debe
 *    y "por facturar" si todavía no llega su corte (la fecha se estima con el día de corte de la tarjeta).
 *  - Una compra registrada a medio plan (ej. «cuotas 19 a 36 de 36») guarda las cuotas que ya se habían pagado
 *    (cuotas_previas), el plazo del banco y el monto original: lo pagado antes = monto original − lo registrado.
 *  - Lo que se debe en la tarjeta no cambia porque alguien (ej. un contacto) adelante su parte: eso va en sus deudas.
 */
class CompraCuotasService
{
    public const PAGADA = 'pagada';

    public const FACTURADA = 'facturada';

    public const POR_FACTURAR = 'por_facturar';

    public function __construct(private readonly TarjetaService $tarjetas) {}

    /**
     * Compras en cuotas del hogar con su plan. Sin $todas, solo las que aún tienen algo por pagar.
     *
     * @return array{compras: Collection<int, array>, totales: array{total: float, pagado: float, debo: float, por_facturar: float, proximas: float}}
     */
    public function listar(User $user, bool $todas = false): array
    {
        $compras = MovimientoTarjeta::query()->delHogar($user)->where('tipo', 'compra')->where('cuotas', '>', 1)
            ->with(['tarjeta', 'contacto'])->orderBy('fecha')->orderBy('id')->get()
            ->map(fn (MovimientoTarjeta $m) => $this->plan($m))
            ->filter(fn (array $p) => $todas || $p['debo'] > 0)
            ->sortBy(fn (array $p) => [$p['proxima']['fecha_limite'] ?? '9999-12-31', $p['movimiento']->id])->values();

        return ['compras' => $compras, 'totales' => [
            'total' => round($compras->sum('total'), 2),
            'pagado' => round($compras->sum('pagado'), 2),
            'debo' => round($compras->sum('debo'), 2),
            'por_facturar' => round($compras->sum('por_facturar'), 2),
            'proximas' => round($compras->sum(fn (array $p) => $p['proxima']['monto'] ?? 0), 2), // la próxima cuota de cada una
        ]];
    }

    /**
     * El plan de una compra en cuotas.
     *
     * @return array{movimiento: MovimientoTarjeta, cuota: float, previas: int, plazo: int, total: float, pagado_antes: float, pagado: float, debo: float, facturado_pendiente: float, por_facturar: float, pagadas: int, facturadas: int, proxima: ?array, termina: ?string, deuda: ?Deuda, cuotas: list<array{n: int, numero: int, monto: float, fecha_corte: string, fecha_limite: string, estado: string}>}
     */
    public function plan(MovimientoTarjeta $compra): array
    {
        $tarjeta = $compra->tarjeta;
        $cuota = round((float) $compra->monto / max(1, (int) $compra->cuotas), 2);
        $items = EstadoCuentaItem::where('movimiento_tarjeta_id', $compra->id)->with('estadoCuenta.compromiso')->get()
            ->sortBy(fn (EstadoCuentaItem $i) => [$i->estadoCuenta->fecha_corte->toDateString(), $i->id])->values();

        $cuotas = [];
        $cobrado = 0.0;
        foreach ($items as $k => $item) {
            $estado = $item->estadoCuenta;
            $compromiso = $estado->compromiso;
            $pagada = ! $compromiso || $compromiso->estado === Compromiso::PAGADO || (float) $compromiso->saldo_pendiente <= 0;
            $cuotas[] = ['n' => $k + 1, 'numero' => $compra->numeroCuota($k + 1), 'monto' => round((float) $item->monto, 2),
                'fecha_corte' => $estado->fecha_corte->toDateString(),
                'fecha_limite' => ($compromiso?->fecha_esperada ?? $estado->fecha_limite_pago)->toDateString(),
                'estado' => $pagada ? self::PAGADA : self::FACTURADA];
            $cobrado += (float) $item->monto;
        }

        // Las que faltan: con día de cobro, en el corte que contiene su fecha; sin él, una por corte desde el período abierto
        $corte = null;
        for ($n = count($cuotas) + 1; $n <= (int) $compra->cuotas; $n++) {
            if ($compra->dia_cuota) {
                $corte = $this->tarjetas->proximoCorte($tarjeta, $this->tarjetas->fechaCuota($compra, $n));
            } else {
                $desde = $corte ? $corte->copy()->addDay() : $this->tarjetas->inicioPeriodoAbierto($tarjeta);
                $corte = $this->tarjetas->proximoCorte($tarjeta, $desde);
            }
            $monto = $n === (int) $compra->cuotas ? round((float) $compra->monto - $cobrado, 2) : $cuota;
            $cobrado += $monto;
            $cuotas[] = ['n' => $n, 'numero' => $compra->numeroCuota($n), 'monto' => $monto, 'fecha_corte' => $corte->toDateString(),
                'fecha_limite' => $this->tarjetas->fechaLimite($tarjeta, $corte)->toDateString(), 'estado' => self::POR_FACTURAR];
        }

        $lista = collect($cuotas);
        $registrado = round((float) $compra->monto, 2);
        $total = round(max($registrado, (float) ($compra->monto_original ?? round($registrado + $compra->cuotas_previas * $cuota, 2))), 2);
        $pagadoAhora = round($lista->where('estado', self::PAGADA)->sum('monto'), 2);
        $pagadoAntes = round($total - $registrado, 2);

        return [
            'movimiento' => $compra,
            'cuota' => $cuota,
            'previas' => (int) $compra->cuotas_previas,
            'plazo' => $compra->plazo(),
            'total' => $total,
            'pagado_antes' => $pagadoAntes,
            'pagado' => round($pagadoAntes + $pagadoAhora, 2),
            'debo' => round($registrado - $pagadoAhora, 2),
            'facturado_pendiente' => round($lista->where('estado', self::FACTURADA)->sum('monto'), 2),
            'por_facturar' => round($lista->where('estado', self::POR_FACTURAR)->sum('monto'), 2),
            'pagadas' => (int) $compra->cuotas_previas + $lista->where('estado', self::PAGADA)->count(),
            'facturadas' => (int) $compra->cuotas_previas + $lista->where('estado', '!=', self::POR_FACTURAR)->count(),
            'proxima' => $lista->first(fn (array $c) => $c['estado'] !== self::PAGADA),
            'termina' => $lista->last()['fecha_limite'] ?? null,
            'deuda' => Deuda::where('movimiento_tarjeta_id', $compra->id)->with('contacto')->first(),
            'cuotas' => $cuotas,
        ];
    }

    /**
     * Datos del plan del banco (informativos: no cambian lo que se cobra en la tarjeta).
     *
     * @param  array{cuotas_previas?: ?int, plazo_original?: ?int, monto_original?: numeric|null}  $data
     */
    public function actualizarPlan(MovimientoTarjeta $compra, array $data): MovimientoTarjeta
    {
        if (! $compra->esEnCuotas()) {
            throw ValidationException::withMessages(['cuotas_previas' => 'Solo las compras en cuotas tienen plan.']);
        }
        $previas = (int) ($data['cuotas_previas'] ?? 0);
        $plazo = $data['plazo_original'] ?? null;
        if ($plazo !== null && (int) $plazo < $previas + (int) $compra->cuotas) {
            throw ValidationException::withMessages(['plazo_original' => 'El plazo no puede ser menor que las cuotas ya pagadas más las registradas ('.($previas + $compra->cuotas).').']);
        }
        $original = $data['monto_original'] ?? null;
        if ($original !== null && round((float) $original, 2) < round((float) $compra->monto, 2)) {
            throw ValidationException::withMessages(['monto_original' => 'El monto original no puede ser menor que lo registrado ($ '.number_format((float) $compra->monto, 2).').']);
        }
        $compra->update(['cuotas_previas' => $previas, 'plazo_original' => $plazo, 'monto_original' => $original]);

        return $compra;
    }

    /** Si la tarjeta es del hogar y la compra es suya (para las rutas). */
    public function deLaTarjeta(TarjetaCredito $tarjeta, MovimientoTarjeta $compra): bool
    {
        return (int) $compra->tarjeta_credito_id === (int) $tarjeta->id;
    }
}
