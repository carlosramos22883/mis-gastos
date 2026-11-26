<?php

namespace App\Http\Controllers;

use App\Http\Requests\PrecioRequest;
use App\Http\Requests\ProductoRequest;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\Tienda;
use App\Services\DespensaService;
use App\Services\PreciosEnLineaService;
use App\Services\PrecioService;
use App\Services\ProductoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Opciones de los artículos de la despensa (marca y presentación), con sus precios y su foto. */
class ProductoController extends Controller
{
    public function __construct(private readonly ProductoService $productos, private readonly DespensaService $despensa) {}

    /** La despensa ahora es de artículos. */
    public function index()
    {
        return redirect()->route('articulos.index');
    }

    public function create(Request $request)
    {
        $articulo = $request->user()->articulos()->findOrFail($request->integer('articulo'));

        return view('productos._form', ['articulo' => $articulo, 'articulos' => $this->articulosDelHogar($request)]);
    }

    public function store(ProductoRequest $request)
    {
        $articulo = $request->user()->articulos()->findOrFail($request->validated('articulo_id'));
        $producto = $this->productos->crear($request->user(), $articulo, $request->datos(), $request->file('foto'));

        return response()->json(['success' => true, 'message' => "Opción agregada a {$articulo->nombre}: {$producto->nombreOpcion()}."]);
    }

    public function edit(Request $request, Producto $producto)
    {
        $this->own($request, $producto);

        return view('productos._form', ['producto' => $producto, 'articulo' => $producto->articulo, 'articulos' => $this->articulosDelHogar($request)]);
    }

    public function update(ProductoRequest $request, Producto $producto)
    {
        $this->own($request, $producto);
        $this->productos->actualizar($producto, $request->datos(), $request->file('foto'), $request->boolean('quitar_foto'));

        return response()->json(['success' => true, 'message' => 'Opción actualizada.']);
    }

    public function destroy(Request $request, Producto $producto)
    {
        $this->own($request, $producto);
        $this->productos->eliminar($producto);

        return response()->json(['success' => true, 'message' => 'Opción quitada (con sus precios).']);
    }

    /** Precios de la opción: el último de cada tienda (más barato primero) y el historial. */
    public function precios(Request $request, Producto $producto, PrecioService $precios)
    {
        $this->own($request, $producto);

        return view('productos._precios', [
            'producto' => $producto, 'ultimos' => $precios->ultimosPorTienda($producto), 'historial' => $precios->historial($producto),
            'tiendas' => Tienda::opciones($request->user()), 'hoy' => $this->despensa->hoy($request->user()),
            'fuentes' => app(PreciosEnLineaService::class)->fuentesDelHogar($request->user())->keys()->all(),
            'enlaces' => app(PreciosEnLineaService::class)->enlaces($producto),
        ]);
    }

    public function anotarPrecio(PrecioRequest $request, Producto $producto, PrecioService $precios)
    {
        $this->own($request, $producto);
        $tienda = $request->user()->tiendas()->where('activo', true)->find($request->validated('tienda_id'))
            ?? throw ValidationException::withMessages(['tienda_id' => 'Elige una de tus tiendas.']);
        $precio = $precios->anotar($request->user(), $producto, $tienda, $request->validated());

        return response()->json(['success' => true, 'message' => "Precio anotado: {$tienda->nombre}, $ ".number_format((float) $precio->precio, 2).'.']);
    }

    public function eliminarPrecio(Request $request, Producto $producto, Precio $precio)
    {
        $this->own($request, $producto);
        abort_unless($precio->producto_id === $producto->id && $precio->origen === 'anotado', 404);
        $precio->delete();

        return response()->json(['success' => true, 'message' => 'Precio eliminado.']);
    }

    /** La foto se sirve desde el disco privado, solo a miembros del hogar. */
    public function foto(Request $request, Producto $producto)
    {
        $this->own($request, $producto);
        abort_unless($producto->foto && Storage::disk(ProductoService::DISCO)->exists($producto->foto), 404);

        return Storage::disk(ProductoService::DISCO)->response($producto->foto, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** @return array<int, string> */
    private function articulosDelHogar(Request $request): array
    {
        return $request->user()->articulos()->where('activo', true)->orderBy('nombre')->pluck('nombre', 'id')->all();
    }

    private function own(Request $request, Producto $producto): void
    {
        abort_unless($producto->esDelHogar($request->user()), 404);
    }
}
