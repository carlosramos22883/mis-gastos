<?php

namespace App\Services;

use App\Models\Articulo;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que hay en casa de cada artículo (no de cada opción: «se acabó el cereal»).
 *
 *  - Falta (pasa a la lista de compras): «se está acabando», o se lleva la cuenta y quedan 0 o lo del aviso o menos.
 *  - Al subir la cantidad (se compró) se quita «se está acabando». Al llegar a 0 se borra el vencimiento.
 *  - El vencimiento es solo de los perecederos y se compara por día en la zona horaria del usuario.
 */
class DespensaService
{
    public const ACCIONES = ['sumar', 'restar', 'cantidad', 'se_acabo', 'por_acabarse', 'no_llevar_cuenta', 'vence'];

    /** Días antes del vencimiento en que se avisa. */
    public const DIAS_AVISO_VENCE = 3;

    public function ajustar(Articulo $articulo, string $accion, mixed $valor = null): Articulo
    {
        return DB::transaction(function () use ($articulo, $accion, $valor) {
            $p = Articulo::whereKey($articulo->id)->lockForUpdate()->firstOrFail();
            $antes = $p->en_casa;

            match ($accion) {
                'sumar' => $p->en_casa = min(999, (int) $p->en_casa + 1),
                'restar' => $p->en_casa = max(0, (int) $p->en_casa - 1),
                'cantidad' => $p->en_casa = (int) $valor,
                'se_acabo' => [$p->en_casa, $p->por_acabarse] = [0, false],
                'por_acabarse' => $p->por_acabarse = (bool) $valor,
                'no_llevar_cuenta' => [$p->en_casa, $p->vence_el] = [null, null],
                'vence' => $p->vence_el = $this->fechaVence($p, $valor),
            };
            if ($p->en_casa !== null && $p->en_casa > (int) $antes) {
                $p->por_acabarse = false; // se compró
            }
            if ($p->en_casa === 0) {
                $p->vence_el = null;
            }
            $p->despensa_actualizada_at = now();
            $p->save();

            return $p;
        });
    }

    public function falta(Articulo $articulo): bool
    {
        if (! $articulo->activo) {
            return false;
        }
        if ($articulo->por_acabarse || $articulo->en_casa === 0) {
            return true;
        }

        return $articulo->en_casa !== null && $articulo->avisar_cuando !== null && $articulo->en_casa <= $articulo->avisar_cuando;
    }

    /** Cuántos comprar para llegar a la cantidad ideal (al menos 1 si falta). */
    public function porComprar(Articulo $articulo): int
    {
        if (! $this->falta($articulo)) {
            return 0;
        }

        return max(1, (int) $articulo->cantidad_ideal - (int) $articulo->en_casa);
    }

    /**
     * Estado del vencimiento: null si no aplica; si no, ['dias' => n, 'texto' => …, 'aviso' => bool].
     *
     * @return array{dias: int, texto: string, aviso: bool}|null
     */
    public function vencimiento(Articulo $articulo, Carbon $hoy): ?array
    {
        if ($articulo->duracion !== 'perecedero' || ! $articulo->vence_el || $articulo->en_casa === 0) {
            return null;
        }
        $dias = (int) $hoy->copy()->startOfDay()->diffInDays(Carbon::parse($articulo->vence_el->toDateString())->startOfDay(), false);
        $texto = match (true) {
            $dias < 0 => 'Venció el '.$articulo->vence_el->format('d/m'),
            $dias === 0 => 'Vence hoy',
            $dias === 1 => 'Vence mañana',
            default => "Vence en {$dias} días",
        };

        return ['dias' => $dias, 'texto' => $texto, 'aviso' => $dias <= self::DIAS_AVISO_VENCE];
    }

    /** Estado para la pantalla y la API después de un cambio. */
    public function estado(Articulo $articulo, Carbon $hoy): array
    {
        return [
            'en_casa' => $articulo->en_casa,
            'por_acabarse' => $articulo->por_acabarse,
            'vence_el' => $articulo->vence_el?->toDateString(),
            'vencimiento' => $this->vencimiento($articulo, $hoy),
            'falta' => $this->falta($articulo),
            'por_comprar' => $this->porComprar($articulo),
        ];
    }

    public function hoy(User $user): Carbon
    {
        return Carbon::parse(Carbon::now($user->zona_horaria ?: config('app.timezone'))->toDateString());
    }

    private function fechaVence(Articulo $articulo, mixed $valor): ?Carbon
    {
        if ($articulo->duracion !== 'perecedero') {
            throw ValidationException::withMessages(['valor' => 'Solo los artículos perecederos llevan fecha de vencimiento.']);
        }

        return $valor ? Carbon::parse($valor) : null;
    }
}
