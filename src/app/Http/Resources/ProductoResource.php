<?php

namespace App\Http\Resources;

use App\Models\Precio;
use App\Models\Producto;
use App\Models\ProductoEnLinea;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Producto (una opción de un artículo; con "mejor_precio" en la lista de artículos; con "con_detalle": precios, historial y ligas en línea)
 */
class ProductoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'articulo_id' => $this->articulo_id,
            'articulo' => $this->articulo?->nombre,
            'orden' => $this->orden,
            'nombre' => $this->nombre,
            'marca' => $this->marca,
            'cantidad' => $this->cantidad !== null ? rtrim(rtrim((string) $this->cantidad, '0'), '.') : null,
            'unidad' => $this->unidad,
            'presentacion' => $this->presentacion(),
            'nombre_opcion' => $this->nombreOpcion(),
            'nombre_completo' => $this->nombreCompleto(),
            'codigo_barras' => $this->codigo_barras,
            'notas' => $this->notas,
            'foto_url' => $this->urlFoto(true), // requiere el token
            'mejor_precio' => $this->mejor_precio, // el más conveniente de esta opción (en la lista de artículos)
            'precios' => $this->when((bool) $this->con_detalle, fn () => $this->ultimos->map(fn (Precio $p) => self::precio($p))->values()),
            'historial' => $this->when((bool) $this->con_detalle, fn () => $this->historial->map(fn (Precio $p) => self::precio($p))->values()),
            'en_linea' => $this->when((bool) $this->con_detalle, fn () => $this->enlaces->map(fn (ProductoEnLinea $e) => [
                'fuente' => $e->fuente, 'codigo' => $e->codigo, 'nombre' => $e->nombre, 'url' => $e->url, 'imagen' => $e->imagen,
                'unidades' => $e->unidades, 'consultado_at' => $e->consultado_at?->toIso8601String(), 'error' => $e->error,
            ])->values()),
        ];
    }

    /** Un candidato de OpcionesService (precio de una opción en una tienda) para la API. */
    public static function candidato(array $c): array
    {
        return ['producto_id' => $c['producto']->id, 'opcion' => $c['producto']->nombreOpcion(), 'tienda_id' => $c['tienda_id'], 'tienda' => $c['tienda'],
            'precio' => number_format($c['precio'], 2, '.', ''), 'por_medida' => $c['por_medida'], 'fecha' => $c['fecha']->toDateString(),
            'cuando' => $c['cuando'], 'viejo' => $c['viejo'], 'origen' => $c['origen'], 'sugerida' => $c['sugerida']];
    }

    public static function precio(Precio $p): array
    {
        return ['id' => $p->id, 'tienda_id' => $p->tienda_id, 'tienda' => $p->tienda?->nombre, 'precio' => number_format((float) $p->precio, 2, '.', ''),
            'unidades' => $p->unidades, 'por_unidad' => number_format($p->porUnidad(), 2, '.', ''), 'origen' => $p->origen, 'fecha' => $p->fecha->toDateString()];
    }
}
