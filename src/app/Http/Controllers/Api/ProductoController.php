<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PrecioRequest;
use App\Http\Requests\ProductoRequest;
use App\Http\Resources\ProductoResource;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\ProductoEnLinea;
use App\Services\PreciosEnLineaService;
use App\Services\PrecioService;
use App\Services\ProductoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class ProductoController extends Controller
{
    public function __construct(
        private readonly ProductoService $productos,
        private readonly PrecioService $precios,
        private readonly PreciosEnLineaService $enLinea,
    ) {}

    #[OA\Get(path: '/api/productos/codigo/{codigo}', summary: 'Buscar una opción por código de barras (al escanear)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'La opción con ese código (articulo_id = su artículo)'), new OA\Response(response: 404, description: 'No está en la despensa: crearla con ese código')])]
    public function porCodigo(Request $request, string $codigo)
    {
        $producto = $request->user()->productos()->where('codigo_barras', preg_replace('/\D/', '', $codigo))->firstOrFail();

        return new ProductoResource($this->detalle($request, $producto));
    }

    #[OA\Post(path: '/api/productos', summary: 'Agregar una opción a un artículo (articulo_id; multipart si lleva foto). Queda al final del orden', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 201, description: 'Creada'), new OA\Response(response: 422, description: 'Error de validación (ej. ya existe)')])]
    public function store(ProductoRequest $request)
    {
        $articulo = $request->user()->articulos()->findOrFail($request->validated('articulo_id'));
        $producto = $this->productos->crear($request->user(), $articulo, $request->datos(), $request->file('foto'));

        return (new ProductoResource($this->detalle($request, $producto)))->response()->setStatusCode(201);
    }

    #[OA\Get(path: '/api/productos/{id}', summary: 'Opción con sus precios por tienda, historial y ligas en línea', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Detalle'), new OA\Response(response: 404, description: 'No existe o es de otro hogar')])]
    public function show(Request $request, Producto $producto)
    {
        return new ProductoResource($this->detalle($request, $producto));
    }

    #[OA\Put(path: '/api/productos/{id}', summary: 'Actualizar opción (articulo_id la pasa a otro artículo; para cambiar la foto: POST con _method=PUT y multipart; quitar_foto=1 la quita)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Actualizado')])]
    public function update(ProductoRequest $request, Producto $producto)
    {
        $this->own($request, $producto);
        $this->productos->actualizar($producto, $request->datos(), $request->file('foto'), $request->boolean('quitar_foto'));

        return new ProductoResource($this->detalle($request, $producto));
    }

    #[OA\Delete(path: '/api/productos/{id}', summary: 'Quitar la opción (con su foto y sus precios)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 204, description: 'Eliminado')])]
    public function destroy(Request $request, Producto $producto)
    {
        $this->own($request, $producto);
        $this->productos->eliminar($producto);

        return response()->noContent();
    }

    #[OA\Get(path: '/api/productos/{id}/foto', summary: 'Foto de la opción (privada)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Imagen'), new OA\Response(response: 404, description: 'Sin foto')])]
    public function foto(Request $request, Producto $producto)
    {
        $this->own($request, $producto);
        abort_unless($producto->foto && Storage::disk(ProductoService::DISCO)->exists($producto->foto), 404);

        return Storage::disk(ProductoService::DISCO)->response($producto->foto, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    #[OA\Post(path: '/api/productos/{id}/precios', summary: 'Anotar un precio visto (tienda_id, precio, unidades = paquete de N, fecha)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 201, description: 'Opción con sus precios'), new OA\Response(response: 422, description: 'Error de validación')])]
    public function anotarPrecio(PrecioRequest $request, Producto $producto)
    {
        $this->own($request, $producto);
        $tienda = $request->user()->tiendas()->where('activo', true)->find($request->validated('tienda_id'))
            ?? throw ValidationException::withMessages(['tienda_id' => 'Elige una de tus tiendas.']);
        $this->precios->anotar($request->user(), $producto, $tienda, $request->validated());

        return (new ProductoResource($this->detalle($request, $producto)))->response()->setStatusCode(201);
    }

    #[OA\Delete(path: '/api/productos/{id}/precios/{precio}', summary: 'Eliminar un precio anotado', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 204, description: 'Eliminado'), new OA\Response(response: 404, description: 'No es un precio anotado de este producto')])]
    public function eliminarPrecio(Request $request, Producto $producto, Precio $precio)
    {
        $this->own($request, $producto);
        abort_unless($precio->producto_id === $producto->id && $precio->origen === 'anotado', 404);
        $precio->delete();

        return response()->noContent();
    }

    #[OA\Get(path: '/api/productos/{id}/en-linea/{fuente}', summary: 'Buscar el producto en una tienda en línea para ligarlo', tags: ['Despensa'], security: [['bearerAuth' => []]],
        description: 'fuente: walmart | donjuan | selectos. Sin q busca por código de barras y, si no sale, por nombre. 30 búsquedas por hogar por hora.',
        responses: [new OA\Response(response: 200, description: 'resultados[]: codigo, nombre, marca, precio, ean, url, imagen, mismo_codigo'), new OA\Response(response: 422, description: 'Sin esa tienda, límite o tienda pausada')])]
    public function buscarEnLinea(Request $request, Producto $producto, string $fuente)
    {
        $this->own($request, $producto);
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['resultados' => $this->enLinea->buscar($request->user(), $producto, $fuente, $request->input('q'))]);
    }

    #[OA\Post(path: '/api/productos/{id}/en-linea/{fuente}', summary: 'Ligar con un resultado (codigo, nombre, url, imagen, precio, unidades)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        description: 'Ligar Walmart liga también Don Juan (y al revés) si el hogar tiene esa tienda.',
        responses: [new OA\Response(response: 201, description: 'Producto con sus ligas')])]
    public function enlazar(Request $request, Producto $producto, string $fuente)
    {
        $this->own($request, $producto);
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:40', 'regex:/^[\w-]+$/'],
            'nombre' => ['required', 'string', 'max:300'],
            'url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'imagen' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'precio' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            'unidades' => ['nullable', 'integer', 'min:1', 'max:999'],
        ]);
        $this->enLinea->enlazar($request->user(), $producto, $fuente, $data);

        return (new ProductoResource($this->detalle($request, $producto)))->response()->setStatusCode(201);
    }

    #[OA\Delete(path: '/api/productos/{id}/en-linea/{fuente}', summary: 'Quitar la liga (los precios leídos se quedan)', tags: ['Despensa'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 204, description: 'Quitada')])]
    public function desenlazar(Request $request, Producto $producto, string $fuente)
    {
        $this->own($request, $producto);
        $this->enLinea->desenlazar(ProductoEnLinea::where('producto_id', $producto->id)->where('fuente', $fuente)->firstOrFail());

        return response()->noContent();
    }

    private function detalle(Request $request, Producto $producto): Producto
    {
        $this->own($request, $producto);
        $producto = $producto->fresh(['articulo']);

        return $producto->setAttribute('ultimos', $this->precios->ultimosPorTienda($producto))->setAttribute('historial', $this->precios->historial($producto))
            ->setAttribute('enlaces', $this->enLinea->enlaces($producto)->values())->setAttribute('con_detalle', true);
    }

    private function own(Request $request, Producto $producto): void
    {
        abort_unless($producto->esDelHogar($request->user()), 404);
    }
}
