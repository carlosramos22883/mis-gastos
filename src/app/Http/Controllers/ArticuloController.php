<?php

namespace App\Http\Controllers;

use App\Http\Requests\ArticuloRequest;
use App\Http\Requests\DespensaRequest;
use App\Models\Articulo;
use App\Models\Catalogos\CategoriaDespensa;
use App\Services\ArticuloService;
use App\Services\DespensaService;
use App\Services\OpcionesService;
use Illuminate\Http\Request;

/** Despensa: los artículos que el hogar compra («Cereal») con sus opciones aceptadas y lo que hay en casa. */
class ArticuloController extends Controller
{
    public function __construct(private readonly ArticuloService $articulos, private readonly DespensaService $despensa) {}

    public function index(Request $request, OpcionesService $opciones)
    {
        $filtros = [
            'buscar' => $request->string('buscar')->trim()->value(),
            'categoria' => $request->integer('categoria') ?: null,
            'importancia' => $request->get('importancia'),
            'archivados' => $request->boolean('archivados'),
            'faltan' => $request->boolean('faltan') && ! $request->boolean('archivados'),
        ];
        $articulos = $this->articulos->lista($request->user(), $filtros);
        $categorias = CategoriaDespensa::opciones($filtros['categoria']);
        $resumen = $this->articulos->resumen($request->user());
        $hoy = $this->despensa->hoy($request->user());
        $estados = $articulos->mapWithKeys(fn (Articulo $a) => [$a->id => $this->despensa->estado($a, $hoy)]);
        $precios = $articulos->mapWithKeys(fn (Articulo $a) => [$a->id => self::preciosDeOpciones($opciones->candidatos($a, $hoy))]);

        return view('articulos.index', compact('articulos', 'filtros', 'categorias', 'resumen', 'estados', 'precios'));
    }

    public function create()
    {
        return view('articulos._form');
    }

    public function store(ArticuloRequest $request)
    {
        $articulo = $this->articulos->crear($request->user(), $request->datos());

        return response()->json(['success' => true, 'message' => "Agregado: {$articulo->nombre}. Ahora agrégale las marcas o presentaciones que aceptas.", 'articulo_id' => $articulo->id]);
    }

    public function edit(Request $request, Articulo $articulo)
    {
        $this->own($request, $articulo);

        return view('articulos._form', compact('articulo'));
    }

    public function update(ArticuloRequest $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $this->articulos->actualizar($articulo, $request->datos());

        return response()->json(['success' => true, 'message' => 'Guardado.']);
    }

    public function destroy(Request $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $borrado = $this->articulos->eliminar($articulo);

        return response()->json(['success' => true, 'message' => $borrado ? "Eliminado: {$articulo->nombre}."
            : "{$articulo->nombre} tenía historial de precios o compras: quedó en «Ya no los compro» para no perderlo."]);
    }

    /** Cambio rápido en lo que hay en casa (sumar, restar, «se está acabando», «se acabó», vencimiento). */
    public function despensa(DespensaRequest $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $articulo = $this->despensa->ajustar($articulo, $request->validated('accion'), $request->validated('valor'));

        return response()->json(['success' => true, 'estado' => $this->despensa->estado($articulo, $this->despensa->hoy($request->user()))]);
    }

    /** Orden de preferencia de las opciones (productos[] = ids, la favorita primero). */
    public function ordenar(Request $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $request->validate(['productos' => ['required', 'array', 'max:100'], 'productos.*' => ['integer']]);
        $this->articulos->ordenar($articulo, $request->input('productos'));

        return response()->json(['success' => true, 'message' => 'Orden guardado.']);
    }

    /**
     * De los candidatos (OpcionesService): el más conveniente de cada opción y la sugerida.
     *
     * @return array{sugerida: ?array, por_opcion: array<int, array>}
     */
    public static function preciosDeOpciones(array $candidatos): array
    {
        $porOpcion = [];
        foreach ($candidatos as $c) {
            $porOpcion[$c['producto']->id] ??= $c; // vienen del más conveniente al menos
        }

        return ['sugerida' => collect($candidatos)->firstWhere('sugerida', true), 'por_opcion' => $porOpcion];
    }

    private function own(Request $request, Articulo $articulo): void
    {
        abort_unless($articulo->esDelHogar($request->user()), 404);
    }
}
