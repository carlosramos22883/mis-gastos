<?php

namespace App\Services;

use App\Models\Articulo;
use App\Models\Precio;
use App\Models\Producto;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Cuál opción de un artículo conviene y dónde: entre las marcas y presentaciones que se aceptan, el último precio de
 * cada una en cada tienda activa.
 *
 *  - Se compara por gramo, mililitro o unidad cuando todas las opciones con precio tienen presentación de la misma
 *    medida (una Coca-Cola de 3 L contra una de 2.5 L); si no, por el precio de una (cada paquete).
 *  - Gana la de menor puntaje = valor × (1 + margen)^lugar (la favorita es el lugar 0): con margen 10 %, cada lugar más
 *    arriba se prefiere mientras no cueste más de 10 % que la de abajo. Sin margen gana la más barata; un empate lo gana
 *    la de más arriba. "equivalente" = el puntaje llevado al tamaño de la favorita (para sumar cosas en la ruta).
 */
class OpcionesService
{
    /** Más de 7 días: el precio se muestra como viejo. */
    public const DIAS_VIEJO = 7;

    /**
     * Los precios de las opciones del artículo: el último de cada opción en cada tienda activa, del más conveniente al
     * menos, con la sugerida marcada. $tiendas limita las tiendas; $sinTienda las quita (donde «No había»).
     *
     * @param  Collection<int, int>|array<int, int>|null  $tiendas
     * @return list<array{producto: Producto, lugar: int, tienda_id: int, tienda: string, precio: float, valor: float, puntaje: float, equivalente: float, por_medida: ?string, fecha: Carbon, dias: int, cuando: string, viejo: bool, origen: string, sugerida: bool}>
     */
    public function candidatos(Articulo $articulo, Carbon $hoy, $tiendas = null, ?int $sinTienda = null): array
    {
        $opciones = $articulo->relationLoaded('opciones') ? $articulo->opciones : $articulo->opciones()->get();
        if ($opciones->isEmpty()) {
            return [];
        }
        $hoy = $hoy->copy()->startOfDay();
        $precios = Precio::with('tienda')->whereIn('producto_id', $opciones->pluck('id'))
            ->when($tiendas !== null, fn ($q) => $q->whereIn('tienda_id', collect($tiendas)->all()))
            ->when($sinTienda, fn ($q) => $q->where('tienda_id', '!=', $sinTienda))
            ->orderByDesc('fecha')->orderByDesc('id')->get()
            ->filter(fn (Precio $p) => $p->tienda?->activo)
            ->unique(fn (Precio $p) => $p->producto_id.'-'.$p->tienda_id);
        if ($precios->isEmpty()) {
            return [];
        }

        $porId = $opciones->keyBy('id');
        $lugares = $opciones->values()->mapWithKeys(fn (Producto $o, int $k) => [$o->id => $k])->all();
        $medidas = $precios->map(fn (Precio $p) => $porId[$p->producto_id]->medida());
        $porMedida = $medidas->every(fn ($m) => $m !== null) && $medidas->pluck(1)->unique()->count() === 1 ? $medidas->first()[1] : null;
        // Tamaño de referencia: el de la opción con precio de más arriba
        $referencia = $porMedida ? $porId[$precios->sortBy(fn (Precio $p) => $lugares[$p->producto_id])->first()->producto_id]->medida()[0] : 1;
        $factor = 1 + max(0, (int) $articulo->margen) / 100;

        $lista = $precios->map(function (Precio $p) use ($porId, $porMedida, $hoy, $lugares, $referencia, $factor) {
            $producto = $porId[$p->producto_id];
            $precio = round($p->porUnidad(), 2);
            $valor = $porMedida ? $precio / max(0.0001, $producto->medida()[0]) : $precio;
            $puntaje = $valor * $factor ** $lugares[$producto->id];
            $dias = (int) $p->fecha->copy()->startOfDay()->diffInDays($hoy, false);

            return ['producto' => $producto, 'lugar' => $lugares[$producto->id], 'tienda_id' => $p->tienda_id, 'tienda' => $p->tienda->nombre,
                'precio' => $precio, 'valor' => $valor, 'puntaje' => $puntaje, 'equivalente' => $puntaje * $referencia,
                'por_medida' => $porMedida ? $this->textoMedida($valor, $porMedida) : null, 'fecha' => $p->fecha, 'dias' => $dias,
                'cuando' => match (true) {
                    $dias <= 0 => 'hoy', $dias === 1 => 'ayer', default => $p->fecha->format('d/m')
                },
                'viejo' => $dias > self::DIAS_VIEJO, 'origen' => $p->origen, 'sugerida' => false];
        })->sortBy(fn ($c) => [round($c['valor'], 6), $c['lugar'], $c['dias']])->values()->all();

        $elegido = $this->elegir($lista);
        $lista[$elegido]['sugerida'] = true;

        return $lista;
    }

    /**
     * La sugerida entre candidatos (índice): la de menor puntaje; en empate, la de más arriba y el precio más reciente.
     *
     * @param  list<array{lugar: int, puntaje: float, dias: int}>  $candidatos
     */
    public function elegir(array $candidatos): int
    {
        $mejor = null;
        foreach ($candidatos as $k => $c) {
            $clave = [round($c['puntaje'], 6), $c['lugar'], $c['dias']];
            if ($mejor === null || $clave < $mejor[1]) {
                $mejor = [$k, $clave];
            }
        }

        return $mejor[0];
    }

    /** La sugerida del artículo (o null si ninguna opción tiene precio). */
    public function sugerida(Articulo $articulo, Carbon $hoy, $tiendas = null, ?int $sinTienda = null): ?array
    {
        return collect($this->candidatos($articulo, $hoy, $tiendas, $sinTienda))->firstWhere('sugerida', true);
    }

    /** «$0.59 por 100 g», «$1.20 por litro», «$0.31 c/u». */
    public function textoMedida(float $valor, string $medida): string
    {
        return match ($medida) {
            'masa' => '$'.number_format($valor * 100, 2).' por 100 g',
            'volumen' => '$'.number_format($valor * 1000, 2).' por litro',
            default => '$'.number_format($valor, 2).' c/u',
        };
    }
}
