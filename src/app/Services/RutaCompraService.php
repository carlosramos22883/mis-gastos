<?php

namespace App\Services;

use App\Models\ListaCompra;
use App\Models\ListaCompraItem;
use App\Models\Tienda;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Ruta de compra: en qué tiendas comprar lo que falta de la lista para gastar menos, contando lo que cuesta ir a una
 * tienda más (gasolina, tiempo, parqueo: lo pone el usuario).
 *
 *  - Cada cosa es un artículo con sus opciones: su precio en cada tienda activa = el último de cada opción (en línea,
 *    anotado o de una compra), con su antigüedad. Una tienda donde esa cosa "No había" en esta lista no cuenta para ella.
 *  - Se prueban todas las combinaciones de tiendas (con 7 tiendas son 127): en cada una, cada cosa va a la opción y
 *    tienda que se sugeriría entre esas tiendas (OpcionesService: la más barata, o la favorita dentro del margen).
 *    Gana la que deja menos cosas sin precio y, entre esas, la de menor costo + costo de ir × (tiendas − 1); el costo de
 *    cada cosa es su "equivalente" (por gramo o litro al tamaño de la favorita y con el margen), para no preferir el
 *    paquete chico solo por costar menos. El total que se muestra es lo que se paga.
 *  - Se compara con la mejor de una sola tienda: cuánto se ahorra yendo a más.
 *  - Lo anotado fuera del catálogo o sin ningún precio queda aparte ("sin precio").
 */
class RutaCompraService
{
    public function __construct(private readonly DespensaService $despensa, private readonly OpcionesService $opciones) {}

    /**
     * @return array{
     *     plan: ?array{tiendas: list<array{tienda: Tienda, items: list<array>, subtotal: float}>, total: float, costo_ir: float, sin_cubrir: list<ListaCompraItem>},
     *     una_tienda: ?array{tienda: Tienda, total: float, sin_cubrir: int},
     *     ahorro: ?float, sin_precio: list<ListaCompraItem>, costo_visita: float, viejos: int
     * }
     */
    public function calcular(ListaCompra $lista, User $user, float $costoVisita): array
    {
        $hoy = $this->despensa->hoy($user)->startOfDay();
        $tiendas = $user->tiendas()->where('activo', true)->orderBy('nombre')->get()->keyBy('id');
        $items = $lista->items()->where('comprado', false)->with('articulo.opciones.articulo')->get();

        // precios[item_id] = candidatos (cada opción en cada tienda) de OpcionesService
        $precios = [];
        $sinPrecio = [];
        foreach ($items as $item) {
            $candidatos = $item->articulo ? $this->opciones->candidatos($item->articulo, $hoy, $tiendas->keys(), $item->no_habia_tienda_id) : [];
            if ($candidatos === []) {
                $sinPrecio[] = $item;
            } else {
                $precios[$item->id] = $candidatos;
            }
        }
        $conPrecio = $items->filter(fn ($i) => isset($precios[$i->id]))->values();
        $candidatas = $tiendas->keys()->filter(fn ($t) => $conPrecio->contains(fn ($i) => collect($precios[$i->id])->contains('tienda_id', $t)))->values()->all();

        $vacio = ['plan' => null, 'una_tienda' => null, 'ahorro' => null, 'sin_precio' => $sinPrecio, 'costo_visita' => $costoVisita, 'viejos' => 0];
        if ($candidatas === []) {
            return $vacio;
        }

        $mejor = null;
        $mejorUna = null;
        $n = count($candidatas);
        for ($mascara = 1; $mascara < (1 << $n); $mascara++) {
            $elegidas = array_values(array_filter($candidatas, fn ($t, $k) => $mascara & (1 << $k), ARRAY_FILTER_USE_BOTH));
            $r = $this->evaluar($conPrecio, $precios, $elegidas);
            if (count($r['usadas']) < count($elegidas)) {
                continue; // una tienda que no aporta nada solo agrega el costo de ir
            }
            $costo = $r['puntos'] + $costoVisita * (count($elegidas) - 1);
            $clave = [$r['sin_cubrir'], round($costo, 2), count($elegidas)];
            if ($mejor === null || $clave < $mejor['clave']) {
                $mejor = ['clave' => $clave, 'elegidas' => $elegidas, 'r' => $r];
            }
            if (count($elegidas) === 1 && ($mejorUna === null || [$r['sin_cubrir'], $r['puntos']] < [$mejorUna['r']['sin_cubrir'], $mejorUna['r']['puntos']])) {
                $mejorUna = ['tienda' => $elegidas[0], 'r' => $r];
            }
        }

        $r = $mejor['r'];
        $plan = [];
        $viejos = 0;
        foreach ($r['asignacion'] as $tiendaId => $lineas) {
            $plan[] = ['tienda' => $tiendas[$tiendaId], 'subtotal' => round(array_sum(array_column($lineas, 'subtotal')), 2), 'items' => $lineas];
            $viejos += count(array_filter($lineas, fn ($l) => $l['viejo']));
        }
        usort($plan, fn ($a, $b) => $b['subtotal'] <=> $a['subtotal']); // la de la compra grande primero
        $costoIr = round($costoVisita * (count($plan) - 1), 2);
        $una = $mejorUna ? ['tienda' => $tiendas[$mejorUna['tienda']], 'total' => $mejorUna['r']['total'], 'sin_cubrir' => $mejorUna['r']['sin_cubrir']] : null;
        $comparables = $una && count($plan) > 1 && $una['sin_cubrir'] === $r['sin_cubrir'];

        return [
            'plan' => ['tiendas' => $plan, 'total' => $r['total'], 'costo_ir' => $costoIr,
                'sin_cubrir' => $conPrecio->filter(fn ($i) => ! in_array($i->id, $r['cubiertos'], true))->values()->all()],
            'una_tienda' => $una,
            'ahorro' => $comparables && $una['total'] > $r['total'] ? round($una['total'] - $r['total'], 2) : null,
            'sin_precio' => $sinPrecio,
            'costo_visita' => $costoVisita,
            'viejos' => $viejos,
        ];
    }

    /** Cada cosa a la opción y tienda sugerida entre las elegidas. */
    private function evaluar(Collection $items, array $precios, array $elegidas): array
    {
        $asignacion = [];
        $cubiertos = [];
        $total = 0.0;
        $puntos = 0.0;
        foreach ($items as $item) {
            $opciones = array_values(array_filter($precios[$item->id], fn ($c) => in_array($c['tienda_id'], $elegidas, true)));
            if ($opciones === []) {
                continue;
            }
            $p = $opciones[$this->opciones->elegir($opciones)];
            $tiendaId = $p['tienda_id'];
            $subtotal = round($p['precio'] * $item->cantidad, 2);
            $asignacion[$tiendaId][] = ['item' => $item, 'producto_id' => $p['producto']->id, 'opcion' => $p['producto']->nombreOpcion(),
                'por_unidad' => $p['precio'], 'por_medida' => $p['por_medida'], 'subtotal' => $subtotal, 'cuando' => $p['cuando'], 'viejo' => $p['viejo']];
            $cubiertos[] = $item->id;
            $total += $subtotal;
            $puntos += $p['equivalente'] * $item->cantidad;
        }

        return ['asignacion' => $asignacion, 'usadas' => array_keys($asignacion), 'cubiertos' => $cubiertos,
            'sin_cubrir' => $items->count() - count($cubiertos), 'total' => round($total, 2), 'puntos' => $puntos];
    }
}
