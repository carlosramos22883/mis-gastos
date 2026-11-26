<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CompraPlanRequest;
use App\Models\MovimientoTarjeta;
use App\Services\CompraCuotasService;
use App\Services\DeudorService;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Tag(name: 'Compras en cuotas', description: 'Compras de tarjeta en cuotas: total, pagado, lo que se debe y cada cuota')]
class CompraCuotasController extends Controller
{
    public function __construct(private readonly CompraCuotasService $compras, private readonly DeudorService $deudas) {}

    #[OA\Get(path: '/api/compras-en-cuotas', summary: 'Compras en cuotas con lo que se debe y los totales', tags: ['Compras en cuotas'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'todas', in: 'query', description: '1: también las ya pagadas', schema: new OA\Schema(type: 'boolean'))],
        responses: [new OA\Response(response: 200, description: '{data: {totales, compras}} (cada compra sin la lista de cuotas)')])]
    public function index(Request $request)
    {
        $lista = $this->compras->listar($request->user(), $request->boolean('todas'));
        $dinero = fn ($v) => number_format((float) $v, 2, '.', '');

        return response()->json(['data' => [
            'totales' => array_map($dinero, $lista['totales']),
            'compras' => $lista['compras']->map(fn (array $p) => $this->compra($p, false))->values(),
        ]]);
    }

    #[OA\Get(path: '/api/compras-en-cuotas/{id}', summary: 'Una compra en cuotas con cada cuota (estado: pagada | facturada | por_facturar) y quién la debe', tags: ['Compras en cuotas'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Detalle'), new OA\Response(response: 404, description: 'No existe, es de otro hogar o no es en cuotas')])]
    public function show(Request $request, MovimientoTarjeta $movimiento)
    {
        $this->own($request, $movimiento);

        return response()->json(['data' => $this->compra($this->compras->plan($movimiento), true)]);
    }

    #[OA\Put(path: '/api/compras-en-cuotas/{id}/plan', summary: 'Datos del plan del banco (cuotas ya pagadas antes, plazo, monto original); no cambia lo que se cobra', tags: ['Compras en cuotas'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(property: 'cuotas_previas', type: 'integer', example: 18), new OA\Property(property: 'plazo_original', type: 'integer', example: 36),
            new OA\Property(property: 'monto_original', type: 'string', example: '319.00'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Detalle actualizado'), new OA\Response(response: 422, description: 'Error de validación')])]
    public function plan(CompraPlanRequest $request, MovimientoTarjeta $movimiento)
    {
        $this->own($request, $movimiento);
        $this->compras->actualizarPlan($movimiento, $request->validated());

        return response()->json(['data' => $this->compra($this->compras->plan($movimiento->fresh()), true)]);
    }

    private function compra(array $p, bool $detalle): array
    {
        $dinero = fn ($v) => number_format((float) $v, 2, '.', '');
        $m = $p['movimiento'];
        $deuda = $p['deuda'];

        return [
            'id' => $m->id,
            'descripcion' => $m->descripcion,
            'fecha' => $m->fecha->toDateString(),
            'tarjeta' => ['id' => $m->tarjeta->id, 'nombre' => $m->tarjeta->nombre, 'color' => $m->tarjeta->color],
            'cuota' => $dinero($p['cuota']),
            'cuotas_registradas' => (int) $m->cuotas,
            'cuotas_previas' => $p['previas'],
            'plazo' => $p['plazo'],
            'plazo_original' => $m->plazo_original,
            'monto_registrado' => $dinero($m->monto),
            'monto_original' => $m->monto_original !== null ? $dinero($m->monto_original) : null,
            'total' => $dinero($p['total']),
            'pagado_antes' => $dinero($p['pagado_antes']),
            'pagado' => $dinero($p['pagado']),
            'debo' => $dinero($p['debo']),
            'facturado_pendiente' => $dinero($p['facturado_pendiente']),
            'por_facturar' => $dinero($p['por_facturar']),
            'pagadas' => $p['pagadas'],
            'facturadas' => $p['facturadas'],
            'proxima' => $p['proxima'] ? ['numero' => $p['proxima']['numero'], 'monto' => $dinero($p['proxima']['monto']),
                'fecha_corte' => $p['proxima']['fecha_corte'], 'fecha_limite' => $p['proxima']['fecha_limite'], 'estado' => $p['proxima']['estado']] : null,
            'termina' => $p['termina'],
            'deuda' => $deuda ? ['id' => $deuda->id, 'contacto_id' => $deuda->contacto_id, 'contacto' => $deuda->contacto->nombreCompleto(),
                'pagado' => $dinero($deuda->pagado()), 'pendiente' => $dinero($deuda->pendiente()), 'vencido' => $dinero($this->deudas->vencido($deuda))] : null,
            'cuotas' => $this->when($detalle, fn () => array_map(fn (array $c) => ['numero' => $c['numero'], 'monto' => $dinero($c['monto']),
                'fecha_corte' => $c['fecha_corte'], 'fecha_limite' => $c['fecha_limite'], 'estado' => $c['estado']], $p['cuotas'])),
        ];
    }

    private function when(bool $condicion, callable $valor): mixed
    {
        return $condicion ? $valor() : null;
    }

    private function own(Request $request, MovimientoTarjeta $movimiento): void
    {
        abort_unless($movimiento->esDelHogar($request->user()) && $movimiento->esEnCuotas(), 404);
    }
}
