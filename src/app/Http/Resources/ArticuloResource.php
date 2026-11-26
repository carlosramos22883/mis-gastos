<?php

namespace App\Http\Resources;

use App\Models\Articulo;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Articulo (con "estado" de DespensaService::estado y "candidatos" de OpcionesService; con "con_detalle": todos los precios)
 */
class ArticuloResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $candidatos = $this->candidatos ?? [];
        $mejor = [];
        foreach ($candidatos as $c) {
            $mejor[$c['producto']->id] ??= ProductoResource::candidato($c);
        }
        $sugerida = collect($candidatos)->firstWhere('sugerida', true);

        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'categoria_despensa_id' => $this->categoria_despensa_id,
            'categoria' => $this->categoria?->nombre,
            'importancia' => $this->importancia,
            'duracion' => $this->duracion,
            'cantidad_ideal' => $this->cantidad_ideal,
            'avisar_cuando' => $this->avisar_cuando,
            'margen' => $this->margen,
            'notas' => $this->notas,
            'activo' => (bool) $this->activo,
            'foto_url' => $this->urlFoto(true),
            'estado' => $this->estado, // en_casa, por_acabarse, vence_el, vencimiento{texto, aviso}, falta, por_comprar
            'opciones' => $this->opciones->map(fn (Producto $p) => (new ProductoResource($p->setAttribute('mejor_precio', $mejor[$p->id] ?? null)))->resolve($request))->values(),
            'sugerida' => $sugerida ? ProductoResource::candidato($sugerida) : null,
            'precios' => $this->when((bool) $this->con_detalle, fn () => collect($candidatos)->map(fn ($c) => ProductoResource::candidato($c))->values()),
        ];
    }
}
