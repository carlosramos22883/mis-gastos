<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompraPlanRequest;
use App\Models\MovimientoTarjeta;
use App\Services\CompraCuotasService;
use Illuminate\Http\Request;

/** Compras de tarjeta en cuotas: el total de cada una, lo pagado, lo que se debe y sus cuotas (la lógica está en CompraCuotasService). */
class CompraCuotasController extends Controller
{
    public function __construct(private readonly CompraCuotasService $compras) {}

    public function index(Request $request)
    {
        $todas = $request->boolean('todas');

        return view('compras-cuotas.index', $this->compras->listar($request->user(), $todas) + ['todas' => $todas]);
    }

    public function show(Request $request, MovimientoTarjeta $movimiento)
    {
        $this->own($request, $movimiento);

        return view('compras-cuotas.show', ['plan' => $this->compras->plan($movimiento)]);
    }

    public function editarPlan(Request $request, MovimientoTarjeta $movimiento)
    {
        $this->own($request, $movimiento);

        return view('compras-cuotas._plan_form', ['compra' => $movimiento]);
    }

    public function guardarPlan(CompraPlanRequest $request, MovimientoTarjeta $movimiento)
    {
        $this->own($request, $movimiento);
        $this->compras->actualizarPlan($movimiento, $request->validated());

        return response()->json(['success' => true, 'message' => 'Plan actualizado.']);
    }

    private function own(Request $request, MovimientoTarjeta $movimiento): void
    {
        abort_unless($movimiento->esDelHogar($request->user()) && $movimiento->esEnCuotas(), 404);
    }
}
