<?php

namespace App\Http\Resources;

use App\Models\Contacto;
use App\Models\Deuda;
use App\Models\DeudaPago;
use App\Services\DeudorService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contacto (con prestado, pagado y pendiente de DeudorService::resumir) */
class ContactoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $dinero = fn ($v) => number_format((float) $v, 2, '.', '');

        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'apellido' => $this->apellido,
            'nombre_completo' => $this->nombreCompleto(),
            'tipo_contacto_id' => $this->tipo_contacto_id,
            'tipo' => $this->tipoContacto?->nombre,
            'telefono' => $this->telefono,
            'email' => $this->email,
            'notas' => $this->notas,
            'foto_url' => $this->urlFoto(true), // requiere el token
            'activo' => (bool) $this->activo,
            'prestado' => $dinero($this->prestado),
            'pagado' => $dinero($this->pagado),
            'pendiente' => $dinero($this->pendiente),
            'deudas_abiertas' => (int) $this->deudas_abiertas,
            'vencido' => $dinero($this->vencido ?? 0), // lo que ya debería haber pagado (en cuotas: solo las vencidas)
            'a_favor' => $dinero($this->a_favor ?? 0), // lo que pagó de más y dejó para lo próximo que deba
            'pagos_a_favor' => $this->when((bool) $this->con_detalle, fn () => DeudaPago::where('contacto_id', $this->id)->whereNull('deuda_id')->orderBy('fecha')->get()
                ->map(fn ($p) => ['id' => $p->id, 'user_id' => $p->user_id, 'fecha' => $p->fecha->toDateString(), 'monto' => $dinero($p->monto),
                    'destino' => $p->destino, 'comentario' => $p->comentario])->values()),
            'deudas' => $this->when((bool) $this->con_detalle, fn () => $this->deudas->map(fn (Deuda $d) => [
                'id' => $d->id, 'user_id' => $d->user_id, 'descripcion' => $d->descripcion, 'comentario' => $d->comentario,
                'fecha' => $d->fecha->toDateString(), 'origen' => $d->origen, 'monto' => $dinero($d->monto),
                'pagado' => $dinero($d->pagado()), 'pendiente' => $dinero($d->pendiente()), 'estado' => $d->estado(),
                'vencido' => $dinero(app(DeudorService::class)->vencido($d)),
                // Deuda ligada a una compra en cuotas (ej. una compra a plazos con la tarjeta): cada cuota con su vencimiento
                'compra_en_cuotas_id' => $d->movimientoTarjeta?->esEnCuotas() ? $d->movimiento_tarjeta_id : null,
                'cuotas' => ($cuotas = app(DeudorService::class)->cuotas($d)) === null ? null : array_map(fn (array $c) => ['numero' => $c['numero'],
                    'plazo' => $d->movimientoTarjeta->plazo(), 'monto' => $dinero($c['monto']), 'vence' => $c['vence'], 'pagado' => $dinero($c['pagado']),
                    'estado' => $c['estado']], $cuotas), // estado: pagada | adelantada | parcial | vencida | por_vencer
                'pagos' => $d->pagos->map(fn ($p) => ['id' => $p->id, 'user_id' => $p->user_id, 'fecha' => $p->fecha->toDateString(),
                    'monto' => $dinero($p->monto), 'adelanto' => (bool) $p->adelanto, 'destino' => $p->destino, 'comentario' => $p->comentario])->values(),
            ])->values()),
        ];
    }
}
