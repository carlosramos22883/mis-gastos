<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloRequest;
use App\Http\Requests\DespensaRequest;
use App\Http\Resources\ArticuloResource;
use App\Models\Articulo;
use App\Services\ArticuloService;
use App\Services\DespensaService;
use App\Services\OpcionesService;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Tag(name: 'Despensa', description: 'Artículos del hogar («Cereal»), sus opciones aceptadas (productos), lo que hay en casa, precios y ligas en línea')]
class ArticuloController extends Controller
{
    public function __construct(private readonly ArticuloService $articulos, private readonly DespensaService $despensa, private readonly OpcionesService $opciones) {}

    #[OA\Get(path: '/api/articulos', summary: 'Artículos con lo que hay en casa y sus opciones (básicos primero)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        description: 'Filtros: buscar (artículo, opción, marca o código), categoria (id), importancia (basico|ocasional), faltan=1, archivados=1. '
            .'Cada artículo trae opciones[] (la favorita primero, cada una con mejor_precio) y sugerida (la opción y tienda que conviene). meta.resumen = {faltan, por_vencer}.',
        responses: [new OA\Response(response: 200, description: 'Lista')])]
    public function index(Request $request)
    {
        $filtros = [
            'buscar' => $request->string('buscar')->trim()->value(),
            'categoria' => $request->integer('categoria') ?: null,
            'importancia' => $request->get('importancia'),
            'archivados' => $request->boolean('archivados'),
            'faltan' => $request->boolean('faltan') && ! $request->boolean('archivados'),
        ];
        $hoy = $this->despensa->hoy($request->user());
        $lista = $this->articulos->lista($request->user(), $filtros)
            ->each(fn (Articulo $a) => $a->setAttribute('estado', $this->despensa->estado($a, $hoy))->setAttribute('candidatos', $this->opciones->candidatos($a, $hoy)));

        return ArticuloResource::collection($lista)->additional(['meta' => ['resumen' => $this->articulos->resumen($request->user())]]);
    }

    #[OA\Post(path: '/api/articulos', summary: 'Crear artículo (luego se le agregan opciones en /api/productos)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 201, description: 'Creado'), new OA\Response(response: 422, description: 'Error de validación (ej. ya existe)')])]
    public function store(ArticuloRequest $request)
    {
        $articulo = $this->articulos->crear($request->user(), $request->datos());

        return (new ArticuloResource($this->detalle($request, $articulo)))->response()->setStatusCode(201);
    }

    #[OA\Get(path: '/api/articulos/{id}', summary: 'Artículo con sus opciones y todos los precios (precios[]: cada opción en cada tienda, del más conveniente al menos)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Detalle'), new OA\Response(response: 404, description: 'No existe o es de otro hogar')])]
    public function show(Request $request, Articulo $articulo)
    {
        return new ArticuloResource($this->detalle($request, $articulo));
    }

    #[OA\Put(path: '/api/articulos/{id}', summary: 'Actualizar artículo (margen = % más por la favorita, vacío = siempre la más barata)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Actualizado')])]
    public function update(ArticuloRequest $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $this->articulos->actualizar($articulo, $request->datos());

        return new ArticuloResource($this->detalle($request, $articulo));
    }

    #[OA\Delete(path: '/api/articulos/{id}', summary: 'Eliminar artículo (con historial de precios o compras se archiva)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'eliminado: true si se borró, false si se archivó')])]
    public function destroy(Request $request, Articulo $articulo)
    {
        $this->own($request, $articulo);

        return response()->json(['eliminado' => $this->articulos->eliminar($articulo)]);
    }

    #[OA\Patch(path: '/api/articulos/{id}/despensa', summary: 'Cambio rápido de lo que hay en casa', tags: ['Despensa'], security: [['bearerAuth' => []]],
        description: 'accion: sumar | restar | cantidad (valor = cuántos) | se_acabo | por_acabarse (valor 1/0) | no_llevar_cuenta | vence (valor = Y-m-d o vacío). Devuelve el estado.',
        responses: [new OA\Response(response: 200, description: 'Estado'), new OA\Response(response: 422, description: 'Error de validación')])]
    public function despensa(DespensaRequest $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $articulo = $this->despensa->ajustar($articulo, $request->validated('accion'), $request->validated('valor'));

        return response()->json(['estado' => $this->despensa->estado($articulo, $this->despensa->hoy($request->user()))]);
    }

    #[OA\Put(path: '/api/articulos/{id}/orden', summary: 'Orden de preferencia de sus opciones: productos = [ids], la favorita primero (todas)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Artículo'), new OA\Response(response: 422, description: 'Faltan o sobran opciones')])]
    public function ordenar(Request $request, Articulo $articulo)
    {
        $this->own($request, $articulo);
        $request->validate(['productos' => ['required', 'array', 'max:100'], 'productos.*' => ['integer']]);
        $this->articulos->ordenar($articulo, $request->input('productos'));

        return new ArticuloResource($this->detalle($request, $articulo));
    }

    private function detalle(Request $request, Articulo $articulo): Articulo
    {
        $this->own($request, $articulo);
        $articulo = $articulo->fresh(['categoria', 'opciones.articulo']);
        $hoy = $this->despensa->hoy($request->user());

        return $articulo->setAttribute('estado', $this->despensa->estado($articulo, $hoy))
            ->setAttribute('candidatos', $this->opciones->candidatos($articulo, $hoy))->setAttribute('con_detalle', true);
    }

    private function own(Request $request, Articulo $articulo): void
    {
        abort_unless($articulo->esDelHogar($request->user()), 404);
    }
}
