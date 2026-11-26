<?php

namespace App\Services;

use App\Models\CategoriaPersonal;
use App\Models\Contacto;
use App\Models\Deuda;
use App\Models\DeudaPago;
use App\Models\EventoParticipante;
use App\Models\MovimientoCuenta;
use App\Models\MovimientoEfectivo;
use App\Models\MovimientoTarjeta;
use App\Models\User;
use App\Support\MovimientoVinculado;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deudas de contactos ("nos deben").
 *
 *  - Una deuda puede salir del efectivo, de una cuenta o de una tarjeta (se crea ese movimiento con la
 *    categoría "Préstamos a terceros") o solo anotarse ("ninguno") si el dinero ya estaba registrado.
 *  - También puede ligarse a un gasto ya registrado ("vinculada"; ej. una compra con la tarjeta que hizo otra persona):
 *    si es por el monto completo, el gasto pasa a "Préstamos a terceros"; al eliminar la deuda el gasto se queda.
 *  - Un pago entra al efectivo o a una cuenta (categoría "Cobros de deudas") y se reparte entre las deudas
 *    pendientes del contacto, de la más antigua a la más reciente, o se aplica a una sola.
 *  - Lo pagado y lo pendiente se calculan de los pagos; nunca se guardan.
 *  - Los movimientos ligados a una deuda se modifican desde el contacto (App\Support\MovimientoVinculado).
 *  - Deuda en cuotas: la ligada a una compra de tarjeta en cuotas (ej. la refri que se compró para otra persona). Cada
 *    cuota vence en la fecha límite del corte en que entra a la tarjeta; "vencido" = lo de las cuotas vencidas sin pagar.
 *    Un pago cubre primero lo vencido (de la deuda más antigua a la más reciente) y lo que sobra se aplica a las cuotas
 *    que faltan: de la última hacia atrás (adelanto, por defecto) o a las próximas. Los pagos normales llenan las cuotas
 *    desde la primera y los adelantos desde la última.
 */
class DeudorService
{
    public const CATEGORIA_PRESTAMO = 'Préstamos a terceros';

    public const CATEGORIA_COBRO = 'Cobros de deudas';

    public const SOBRANTE_ULTIMAS = 'ultimas';

    public const SOBRANTE_PROXIMAS = 'proximas';

    public function __construct(
        private readonly MovimientoEfectivoService $efectivo,
        private readonly CuentaService $cuentas,
        private readonly TarjetaService $tarjetas,
        private readonly CompraCuotasService $compras,
    ) {}

    /** Contactos del hogar que tienen deudas, con lo prestado, lo pagado y lo pendiente ("Nos deben"). */
    public function listar(User $user): Collection
    {
        return $user->contactos()->whereHas('deudas')->with(['deudas' => fn ($q) => $q->withSum('pagos', 'monto')])
            ->orderByDesc('activo')->orderBy('nombre')->get()
            ->each(fn (Contacto $c) => $this->resumir($c));
    }

    /** Agrega prestado, pagado, pendiente y deudas_abiertas al contacto (con sus deudas cargadas). */
    public function resumir(Contacto $contacto): Contacto
    {
        $deudas = $contacto->relationLoaded('deudas') ? $contacto->deudas : $contacto->deudas()->withSum('pagos', 'monto')->get();
        $contacto->setAttribute('prestado', round((float) $deudas->sum('monto'), 2));
        $contacto->setAttribute('pagado', round($deudas->sum(fn (Deuda $d) => $d->pagado()), 2));
        $contacto->setAttribute('pendiente', round($deudas->sum(fn (Deuda $d) => $d->pendiente()), 2));
        $contacto->setAttribute('deudas_abiertas', $deudas->filter(fn (Deuda $d) => $d->pendiente() > 0)->count());
        $contacto->setAttribute('vencido', round($deudas->sum(fn (Deuda $d) => $this->vencido($d)), 2));
        $contacto->setAttribute('a_favor', $this->aFavor($contacto));

        return $contacto;
    }

    /**
     * @param  array{descripcion: string, monto: numeric, fecha: string, origen: string, comentario?: ?string, user_id?: ?int}  $data
     *                                                                                                                                 origen: "efectivo" | "cuenta:{id}" | "tarjeta:{id}" | "ninguno"
     */
    public function registrarDeuda(User $user, Contacto $contacto, array $data): Deuda
    {
        $quien = $data['user_id'] ?? $user->id;
        $base = ['descripcion' => "Préstamo a {$contacto->nombreCompleto()}: {$data['descripcion']}", 'monto' => $data['monto'], 'fecha' => $data['fecha'], 'contacto_id' => $contacto->id,
            'user_id' => $quien, 'categoria_personal_id' => $this->categoria($user, self::CATEGORIA_PRESTAMO, 'egreso')];

        return DB::transaction(function () use ($user, $contacto, $data, $quien, $base) {
            $deuda = ['user_id' => $quien, 'descripcion' => $data['descripcion'], 'comentario' => $data['comentario'] ?? null,
                'monto' => $data['monto'], 'fecha' => $data['fecha']];
            $origen = $data['origen'];

            if ($origen === 'efectivo') {
                $mov = $this->efectivo->registrar($user, $base + ['tipo' => 'egreso']);
                $deuda += ['origen' => 'efectivo', 'movimiento_efectivo_id' => $mov->id];
            } elseif (preg_match('/^cuenta:(\d+)$/', $origen, $m)) {
                $cuenta = $user->cuentas()->where('activo', true)->find($m[1]) ?? throw ValidationException::withMessages(['origen' => 'Selecciona una cuenta válida.']);
                $mov = $this->cuentas->registrarMovimiento($cuenta, $base + ['tipo' => 'egreso']);
                $deuda += ['origen' => 'cuenta', 'movimiento_cuenta_id' => $mov->id];
            } elseif (preg_match('/^tarjeta:(\d+)$/', $origen, $m)) {
                $tarjeta = $user->tarjetasCredito()->where('activo', true)->find($m[1]) ?? throw ValidationException::withMessages(['origen' => 'Selecciona una tarjeta válida.']);
                $mov = $this->tarjetas->registrarMovimiento($tarjeta, $base + ['tipo' => 'compra']);
                $deuda += ['origen' => 'tarjeta', 'movimiento_tarjeta_id' => $mov->id];
            } else {
                $deuda += ['origen' => 'ninguno'];
            }

            return $this->aplicarAFavor($contacto->deudas()->create($deuda));
        });
    }

    /** Si el movimiento puede ligarse a una deuda: un gasto propio (no de otro módulo, de una transferencia ni de un compromiso). */
    public function vinculable(Model $movimiento): bool
    {
        $gasto = match (true) {
            $movimiento instanceof MovimientoEfectivo => $movimiento->tipo === 'egreso' && ! $movimiento->es_saldo_arrastrado,
            $movimiento instanceof MovimientoCuenta => $movimiento->tipo === 'egreso',
            $movimiento instanceof MovimientoTarjeta => $movimiento->tipo === 'compra' && ! $movimiento->pago_compromiso_id,
            default => false,
        };

        return $gasto && ! $movimiento->transferencia_id && ! $movimiento->compromiso_id && MovimientoVinculado::modulo($movimiento) === null;
    }

    /**
     * Liga un gasto ya registrado a una deuda nueva del contacto, por todo el monto o por una parte. Con el monto
     * completo el gasto pasa a "Préstamos a terceros" (deja de ser gasto propio); con una parte conserva su categoría.
     *
     * @param  array{descripcion: string, monto: numeric, comentario?: ?string}  $data
     */
    public function vincularMovimiento(User $user, Model $movimiento, Contacto $contacto, array $data): Deuda
    {
        return DB::transaction(function () use ($user, $movimiento, $contacto, $data) {
            $movimiento = $movimiento::whereKey($movimiento->id)->lockForUpdate()->firstOrFail();
            if (! $this->vinculable($movimiento)) {
                throw ValidationException::withMessages(['monto' => 'Este movimiento no se puede ligar a una deuda.']);
            }
            $monto = round((float) $data['monto'], 2);
            if ($monto > (float) $movimiento->monto) {
                throw ValidationException::withMessages(['monto' => 'La deuda no puede superar el monto del movimiento ($ '.number_format((float) $movimiento->monto, 2).').']);
            }
            $completo = $monto === round((float) $movimiento->monto, 2);
            $origen = match (true) {
                $movimiento instanceof MovimientoEfectivo => 'efectivo',
                $movimiento instanceof MovimientoCuenta => 'cuenta',
                default => 'tarjeta',
            };

            $deuda = $contacto->deudas()->create([
                'user_id' => $movimiento->user_id, 'descripcion' => $data['descripcion'], 'comentario' => $data['comentario'] ?? null,
                'monto' => $monto, 'fecha' => $movimiento->fecha, 'origen' => $origen, 'vinculada' => true,
                'categoria_original_id' => $completo ? $movimiento->categoria_personal_id : null, "movimiento_{$origen}_id" => $movimiento->id,
            ]);
            $this->aplicarAFavor($deuda);
            $movimiento->update(['contacto_id' => $contacto->id]
                + ($completo ? ['categoria_personal_id' => $this->categoria($user, self::CATEGORIA_PRESTAMO, 'egreso')] : []));

            return $deuda;
        });
    }

    /**
     * Solo sin pagos; el movimiento que generó también se elimina (con las reglas de su módulo). Si la deuda se ligó
     * a un gasto que ya existía, el gasto se queda y recupera su categoría.
     */
    public function eliminarDeuda(Deuda $deuda): void
    {
        if (EventoParticipante::where('deuda_id', $deuda->id)->exists()) {
            throw ValidationException::withMessages(['deuda' => 'Esta deuda es la parte de un evento: se modifica desde Eventos.']);
        }
        if ($deuda->pagos()->exists()) {
            throw ValidationException::withMessages(['deuda' => 'Esta deuda ya tiene pagos: elimina primero los pagos.']);
        }

        DB::transaction(function () use ($deuda) {
            $movimiento = $deuda->movimientoEfectivo ?? $deuda->movimientoCuenta ?? $deuda->movimientoTarjeta;
            $deuda->delete();
            if (! $deuda->vinculada) {
                $this->eliminarMovimiento($movimiento);
            } elseif ($movimiento && round((float) $deuda->monto, 2) === round((float) $movimiento->monto, 2)) {
                $movimiento->update(['categoria_personal_id' => $deuda->categoria_original_id]); // la deuda le había cambiado la categoría
            }
        });
    }

    /**
     * Cuotas de una deuda ligada a una compra en cuotas (null si no es en cuotas). Si la deuda es solo una parte de la
     * compra, cada cuota es proporcional (la última absorbe los centavos).
     *
     * @return ?list<array{numero: int, monto: float, vence: string, pagado: float, adelantado: float, estado: string}>
     *                                                                                                                  estado: pagada | adelantada | parcial | vencida | por_vencer
     */
    public function cuotas(Deuda $deuda, ?Carbon $hoy = null): ?array
    {
        $compra = $deuda->movimientoTarjeta;
        if (! $compra || ! $compra->esEnCuotas() || (float) $compra->monto <= 0) {
            return null;
        }
        $hoy = ($hoy ?? $this->hoy($deuda))->toDateString();
        $plan = $this->compras->plan($compra)['cuotas'];
        $factor = (float) $deuda->monto / (float) $compra->monto;
        $restante = round((float) $deuda->monto, 2);
        $lista = [];
        foreach ($plan as $k => $c) {
            $monto = $k === count($plan) - 1 ? $restante : round($c['monto'] * $factor, 2);
            $restante = round($restante - $monto, 2);
            $lista[] = ['numero' => $c['numero'], 'monto' => $monto, 'vence' => $c['fecha_limite'], 'pagado' => 0.0, 'adelantado' => 0.0];
        }

        $pagos = $deuda->relationLoaded('pagos') ? $deuda->pagos : $deuda->pagos()->get();
        $normal = round((float) $pagos->where('adelanto', false)->sum('monto'), 2);
        foreach ($lista as &$c) { // los pagos normales, desde la primera
            $parte = min($normal, $c['monto']);
            $c['pagado'] = round($parte, 2);
            $normal = round($normal - $parte, 2);
        }
        unset($c);
        $adelanto = round((float) $pagos->where('adelanto', true)->sum('monto'), 2);
        for ($k = count($lista) - 1; $k >= 0 && $adelanto > 0; $k--) { // los adelantos, desde la última
            $parte = min($adelanto, round($lista[$k]['monto'] - $lista[$k]['pagado'], 2));
            $lista[$k]['adelantado'] = round($parte, 2);
            $lista[$k]['pagado'] = round($lista[$k]['pagado'] + $parte, 2);
            $adelanto = round($adelanto - $parte, 2);
        }

        return array_map(fn (array $c) => $c + ['estado' => match (true) {
            $c['pagado'] >= $c['monto'] => $c['adelantado'] > 0 && $c['vence'] > $hoy ? 'adelantada' : 'pagada',
            $c['vence'] <= $hoy => 'vencida',
            $c['pagado'] > 0 => 'parcial',
            default => 'por_vencer',
        }], $lista);
    }

    /** Lo que ya debería haber pagado: todo lo pendiente o, en una deuda en cuotas, lo de las cuotas vencidas. */
    public function vencido(Deuda $deuda, ?Carbon $hoy = null): float
    {
        $cuotas = $this->cuotas($deuda, $hoy);
        if ($cuotas === null) {
            return max(0, $deuda->pendiente());
        }
        $hoy = ($hoy ?? $this->hoy($deuda))->toDateString();

        return round(collect($cuotas)->filter(fn (array $c) => $c['vence'] <= $hoy)->sum(fn (array $c) => $c['monto'] - $c['pagado']), 2);
    }

    /**
     * Un pago del contacto, en un solo ingreso al efectivo o a una cuenta (o solo anotado).
     *  - Automático: cubre primero lo vencido, de la deuda más antigua a la más reciente; lo que sobra va a las cuotas
     *    que faltan de las deudas en cuotas (sobrante "ultimas": de la última hacia atrás, como adelanto; "proximas": a
     *    las siguientes). Con deuda_id se aplica solo a esa deuda.
     *  - Repartido a mano (reparto): cuánto va a cada deuda; en una deuda en cuotas, "adelanto" lo aplica desde la última.
     *  - Lo que sobra después de pagar (ej. debía $34.99 y pagó $35): "regalo" (se queda en el ingreso, nadie debe nada)
     *    o "a_favor" (queda como saldo a favor del contacto y se aplica solo a lo próximo que deba).
     *
     * @param  array{monto: numeric, fecha: string, destino: string, deuda_id?: ?int, sobrante?: ?string, reparto?: ?list<array{deuda_id: int, monto: numeric, adelanto?: ?bool}>, resto?: ?string, comentario?: ?string, user_id?: ?int}  $data
     *                                                                                                                                                                                                                                            destino: "efectivo" | "cuenta:{id}" | "ninguno" · resto: "regalo" | "a_favor"
     * @return Collection<int, DeudaPago>
     */
    public function registrarPago(User $user, Contacto $contacto, array $data): Collection
    {
        return DB::transaction(function () use ($user, $contacto, $data) {
            Contacto::whereKey($contacto->id)->lockForUpdate()->first();
            $abiertas = $contacto->deudas()->withSum('pagos', 'monto')->with(['pagos', 'movimientoTarjeta'])->orderBy('fecha')->orderBy('id')->get()
                ->filter(fn (Deuda $d) => $d->pendiente() > 0)->values();
            $monto = round((float) $data['monto'], 2);
            $partes = empty($data['reparto']) ? $this->repartoAutomatico($abiertas, $monto, $data) : $this->repartoManual($abiertas, $data['reparto']);
            $asignado = round(collect($partes)->sum(fn ($p) => $p[1]), 2);
            if ($asignado > $monto) {
                throw ValidationException::withMessages(['reparto' => 'Lo repartido ($ '.number_format($asignado, 2).') supera el pago ($ '.number_format($monto, 2).').']);
            }
            $resto = round($monto - $asignado, 2);
            $destinoResto = $data['resto'] ?? null;
            if ($resto > 0 && ! in_array($destinoResto, ['regalo', 'a_favor'], true)) {
                $pendiente = round($abiertas->sum(fn (Deuda $d) => $d->pendiente()), 2);
                throw ValidationException::withMessages(['resto' => $abiertas->isEmpty() || $asignado >= $pendiente
                    ? 'El pago supera lo pendiente ($ '.number_format($pendiente, 2).'): sobran $ '.number_format($resto, 2).'. Elige si es un regalo o si queda a su favor.'
                    : 'Sobran $ '.number_format($resto, 2).' sin repartir. Elige si es un regalo o si queda a su favor.']);
            }
            if ($partes === [] && ($resto <= 0 || $destinoResto === 'regalo')) {
                throw ValidationException::withMessages(['monto' => 'No hay deudas pendientes para aplicar este pago.']);
            }

            $quien = $data['user_id'] ?? $user->id;
            $regalo = $resto > 0 && $destinoResto === 'regalo';
            $mov = ['descripcion' => "Pago de {$contacto->nombreCompleto()}".($regalo ? ' (incluye $ '.number_format($resto, 2).' de más)' : ''), 'monto' => $monto,
                'fecha' => $data['fecha'], 'tipo' => 'ingreso', 'contacto_id' => $contacto->id, 'user_id' => $quien,
                'categoria_personal_id' => $this->categoria($user, self::CATEGORIA_COBRO, 'ingreso')];
            $enlace = ['destino' => 'ninguno'];
            if ($data['destino'] === 'efectivo') {
                $enlace = ['destino' => 'efectivo', 'movimiento_efectivo_id' => $this->efectivo->registrar($user, $mov)->id];
            } elseif (preg_match('/^cuenta:(\d+)$/', $data['destino'], $m)) {
                $cuenta = $user->cuentas()->where('activo', true)->find($m[1]) ?? throw ValidationException::withMessages(['destino' => 'Selecciona una cuenta válida.']);
                $enlace = ['destino' => 'cuenta', 'movimiento_cuenta_id' => $this->cuentas->registrarMovimiento($cuenta, $mov)->id];
            }
            $comunes = $enlace + ['user_id' => $quien, 'contacto_id' => $contacto->id, 'fecha' => $data['fecha'], 'comentario' => $data['comentario'] ?? null];

            $pagos = collect($partes)->map(fn ($p) => $p[0]->pagos()->create($comunes + ['monto' => $p[1], 'adelanto' => $p[2]]));
            if ($resto > 0 && $destinoResto === 'a_favor') {
                $pagos->push(DeudaPago::create($comunes + ['monto' => $resto, 'adelanto' => false, 'deuda_id' => null]));
            }
            if ($regalo) {
                $pagos->push(new DeudaPago(['monto' => $resto, 'comentario' => 'regalo'])); // solo para el mensaje: queda en el ingreso
            }

            return $pagos;
        });
    }

    /** @return list<array{0: Deuda, 1: float, 2: bool}> [deuda, monto, adelanto] */
    private function repartoAutomatico(Collection $abiertas, float $monto, array $data): array
    {
        $deudas = empty($data['deuda_id']) ? $abiertas : $abiertas->where('id', (int) $data['deuda_id'])->values();
        $adelantar = ($data['sobrante'] ?? self::SOBRANTE_ULTIMAS) !== self::SOBRANTE_PROXIMAS;
        $partes = [];
        $resto = $monto;
        foreach ($deudas as $deuda) { // primero lo vencido
            $parte = min($resto, $this->vencido($deuda, Carbon::parse($data['fecha'])));
            if ($parte > 0) {
                $partes[] = [$deuda, round($parte, 2), false];
                $resto = round($resto - $parte, 2);
            }
        }
        foreach ($deudas as $deuda) { // luego lo que falta (en cuotas: adelanto o próximas)
            $yaAplicado = collect($partes)->filter(fn ($p) => $p[0] === $deuda)->sum(fn ($p) => $p[1]);
            $parte = min($resto, round($deuda->pendiente() - $yaAplicado, 2));
            if ($parte > 0) {
                $partes[] = [$deuda, round($parte, 2), $adelantar && $this->cuotas($deuda) !== null];
                $resto = round($resto - $parte, 2);
            }
        }

        return $partes;
    }

    /**
     * @param  list<array{deuda_id: int, monto: numeric, adelanto?: ?bool}>  $reparto
     * @return list<array{0: Deuda, 1: float, 2: bool}>
     */
    private function repartoManual(Collection $abiertas, array $reparto): array
    {
        $partes = [];
        $porDeuda = [];
        foreach ($reparto as $k => $r) {
            $deuda = $abiertas->firstWhere('id', (int) $r['deuda_id'])
                ?? throw ValidationException::withMessages(["reparto.{$k}.deuda_id" => 'Esa deuda ya está pagada o no es de este contacto.']);
            $monto = round((float) $r['monto'], 2);
            if ($monto <= 0) {
                continue;
            }
            $porDeuda[$deuda->id] = round(($porDeuda[$deuda->id] ?? 0) + $monto, 2);
            if ($porDeuda[$deuda->id] > $deuda->pendiente()) {
                throw ValidationException::withMessages(["reparto.{$k}.monto" => "A «{$deuda->descripcion}» solo le faltan $ ".number_format($deuda->pendiente(), 2).'.']);
            }
            $partes[] = [$deuda, $monto, ! empty($r['adelanto']) && $this->cuotas($deuda) !== null];
        }

        return $partes;
    }

    /** Saldo a favor del contacto: lo que pagó de más y dejó para lo próximo que deba. */
    public function aFavor(Contacto $contacto): float
    {
        return round((float) DeudaPago::where('contacto_id', $contacto->id)->whereNull('deuda_id')->sum('monto'), 2);
    }

    /** Al anotarle una deuda nueva, se le aplica su saldo a favor (del más antiguo al más reciente). */
    private function aplicarAFavor(Deuda $deuda): Deuda
    {
        $falta = $deuda->pendiente();
        foreach (DeudaPago::where('contacto_id', $deuda->contacto_id)->whereNull('deuda_id')->orderBy('fecha')->orderBy('id')->lockForUpdate()->get() as $credito) {
            if ($falta <= 0) {
                break;
            }
            $parte = min($falta, (float) $credito->monto);
            if ($parte < (float) $credito->monto) { // lo que no se usa sigue a su favor
                $credito->replicate()->fill(['monto' => round((float) $credito->monto - $parte, 2)])->save();
            }
            $credito->update(['deuda_id' => $deuda->id, 'monto' => round($parte, 2)]);
            $falta = round($falta - $parte, 2);
        }

        return $deuda;
    }

    /** El mensaje después de registrar un pago: a qué se aplicó. */
    public function resumenPago(Collection $pagos): string
    {
        $dinero = fn ($v) => '$ '.number_format((float) $v, 2);
        $partes = $pagos->map(fn (DeudaPago $p) => match (true) {
            ! $p->exists => 'de más (regalo): '.$dinero($p->monto),
            ! $p->deuda_id => 'a su favor: '.$dinero($p->monto),
            default => $p->deuda->descripcion.': '.$dinero($p->monto).($p->adelanto ? ' (adelanto a las últimas cuotas)' : ''),
        });

        return $pagos->count() > 1 ? 'Pago repartido: '.$partes->implode('; ').'.' : 'Pago registrado: '.$partes->first().'.';
    }

    private function hoy(Deuda $deuda): Carbon
    {
        return Carbon::now($deuda->user?->zona_horaria ?: config('app.timezone'));
    }

    /** Elimina el pago y su ingreso; si el ingreso abonó a varias deudas, se eliminan todas sus partes. */
    public function eliminarPago(DeudaPago $pago): void
    {
        DB::transaction(function () use ($pago) {
            $movimiento = $pago->movimientoEfectivo ?? $pago->movimientoCuenta;
            if ($movimiento) {
                DeudaPago::where($pago->movimiento_efectivo_id ? 'movimiento_efectivo_id' : 'movimiento_cuenta_id', $movimiento->id)->get()->each->delete(); // uno a uno: cada borrado avisa (AppServiceProvider)
            } else {
                $pago->delete();
            }
            $this->eliminarMovimiento($movimiento);
        });
    }

    private function eliminarMovimiento(?Model $movimiento): void
    {
        match (true) {
            $movimiento instanceof MovimientoEfectivo => $this->efectivo->eliminar($movimiento),
            $movimiento instanceof MovimientoCuenta => $this->cuentas->eliminarMovimiento($movimiento),
            $movimiento instanceof MovimientoTarjeta => $this->tarjetas->eliminarMovimiento($movimiento),
            default => null,
        };
    }

    private function categoria(User $user, string $nombre, string $tipo): int
    {
        return CategoriaPersonal::firstOrCreate(
            ['hogar_id' => $user->hogar_id, 'nombre' => $nombre, 'tipo' => $tipo],
            ['user_id' => $user->id, 'color' => $tipo === 'egreso' ? '#7C3AED' : '#10B981', 'activo' => true],
        )->id;
    }
}
