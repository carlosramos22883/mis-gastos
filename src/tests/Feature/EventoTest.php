<?php

namespace Tests\Feature;

use App\Models\CategoriaPersonal;
use App\Models\Compromiso;
use App\Models\Deuda;
use App\Models\Evento;
use App\Models\MovimientoEfectivo;
use App\Models\TarjetaCredito;
use App\Models\User;
use App\Services\CompromisoService;
use App\Services\DashboardService;
use App\Services\EventoService;
use App\Services\MovimientoEfectivoService;
use App\Services\PresupuestoService;
use App\Services\TarjetaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Cena del cumpleaños de María (como una tabla): yo, Ana, Beto y María (festejada). Consumo $24.00, propina 10 % ($2.40).
 * Lo de María ($7.50 + $0.75) se reparte entre los otros tres: yo $11.00, Ana $7.70, Beto $7.70.
 */
class EventoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private TarjetaCredito $tarjeta;

    private CategoriaPersonal $comida;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-30 20:00:00');
        $this->user = User::factory()->create(['email_verified_at' => now(), 'fecha_corte_dia' => 22, 'zona_horaria' => 'America/El_Salvador', 'onboarding_completed' => true]);
        foreach (['eventos', 'efectivo', 'cuentas', 'tarjetas', 'deudores', 'contactos', 'compromisos'] as $modulo) {
            foreach (['view', 'create', 'edit', 'delete'] as $accion) {
                $this->user->givePermissionTo(Permission::firstOrCreate(['name' => "{$modulo}.{$accion}", 'guard_name' => 'web']));
            }
        }
        $this->actingAs($this->user);
        $this->tarjeta = $this->user->tarjetasCredito()->create(['nombre' => 'Davivienda Gold', 'limite_credito' => 1000, 'dia_corte' => 7, 'dia_pago' => 1, 'fecha_registro' => '2026-10-08', 'color' => '#DC2626']);
        $this->comida = $this->user->categoriasPersonales()->create(['nombre' => 'Comida fuera', 'tipo' => 'egreso', 'activo' => true, 'color' => '#F97316']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function datos(array $cambios = []): array
    {
        return array_replace([
            'nombre' => 'Cumpleaños de María', 'fecha' => '2026-10-30', 'lugar' => 'Pupusería La Ceiba',
            'propina_tipo' => 'porcentaje', 'propina_valor' => '10',
            'participantes' => [
                ['quien' => 'miembro:'.$this->user->id], ['quien' => 'nuevo:Ana'], ['quien' => 'nuevo:Beto'], ['quien' => 'nuevo:María', 'es_festejado' => true],
            ],
            'pagador' => 0,
            // Cuántos pidió cada uno, en el orden de los participantes (yo, Ana, Beto, María)
            'consumos' => [
                ['descripcion' => 'Pupusas', 'precio' => '2.00', 'cantidades' => [1, 1, 1, 0]],
                ['descripcion' => 'Pastel', 'precio' => '2.50', 'cantidades' => [1, 1, 1, 1]],
                ['descripcion' => 'Café', 'precio' => '3.00', 'cantidades' => [1, 0, 0, 0]],
                ['descripcion' => 'Ensalada', 'precio' => '5.00', 'cantidades' => [0, 0, 0, 1]],
            ],
            'origen' => 'tarjeta:'.$this->tarjeta->id, 'categoria_personal_id' => $this->comida->id,
        ], $cambios);
    }

    private function crear(array $cambios = []): Evento
    {
        $this->postJson(route('eventos.store'), $this->datos($cambios))->assertOk();

        return Evento::latest('id')->firstOrFail();
    }

    /** @return array<string, float> nombre => total */
    private function totales(Evento $evento): array
    {
        $resumen = app(EventoService::class)->resumen($evento->fresh());

        return $evento->fresh()->participantes->mapWithKeys(fn ($p) => [$p->nombre() => $resumen['participantes'][$p->id]['total']])->all();
    }

    public function test_reparte_consumos_propina_y_festejados_y_pago_el_hogar_con_tarjeta(): void
    {
        $evento = $this->crear();
        $resumen = app(EventoService::class)->resumen($evento);

        $this->assertSame([24.0, 2.4, 26.4], [$resumen['subtotal'], $resumen['propina'], $resumen['total']]);
        $this->assertSame([$this->user->name => 11.0, 'Ana' => 7.7, 'Beto' => 7.7, 'María' => 0.0], $this->totales($evento));
        $this->assertSame(15.4, $resumen['por_cobrar']);

        // Un solo movimiento por el total en la tarjeta, ligado al evento
        $compra = $evento->movimientoTarjeta;
        $this->assertSame(['compra', '26.40', 'Evento: Cumpleaños de María', $this->comida->id], [$compra->tipo, $compra->monto, $compra->descripcion, $compra->categoria_personal_id]);
        $this->assertSame(973.6, app(TarjetaService::class)->disponible($this->tarjeta));
        $this->assertFalse(app(TarjetaService::class)->esEditable($compra)); // se modifica desde el evento

        // Ana y Beto nos deben su parte; María (festejada) y yo no
        $this->assertSame(['Ana' => '7.70', 'Beto' => '7.70'], Deuda::with('contacto')->get()->mapWithKeys(fn ($d) => [$d->contacto->nombre => $d->monto])->sortKeys()->all());
    }

    public function test_cobrar_registra_el_ingreso_y_editar_ajusta_deudas_y_pago(): void
    {
        $evento = $this->crear();
        $ana = $evento->participantes->firstWhere(fn ($p) => $p->contacto?->nombre === 'Ana');

        $this->postJson(route('eventos.cobro.store', [$evento, $ana]), ['monto' => '7.70', 'fecha' => '30/10/2026', 'destino' => 'efectivo'])->assertOk();
        $ingreso = MovimientoEfectivo::where('tipo', 'ingreso')->firstOrFail();
        $this->assertSame(['7.70', 'Pago de Ana'], [$ingreso->monto, $ingreso->descripcion]);
        $this->assertSame(7.7, app(EventoService::class)->resumen($evento->fresh())['por_cobrar']);

        // Si su parte quedara por debajo de lo cobrado, no se permite
        $sinPastel = $this->datos();
        $sinPastel['consumos'][1]['cantidades'] = [1, 0, 1, 1];
        $this->putJson(route('eventos.update', $evento), $sinPastel)->assertUnprocessable()->assertJsonValidationErrors('consumos');

        // Subir un precio actualiza el pago (la compra de la tarjeta) y las deudas
        $masCaro = $this->datos();
        $masCaro['consumos'][0]['precio'] = '3.00'; // pupusas a $3: +1.00 a cada uno de los tres
        $this->putJson(route('eventos.update', $evento), $masCaro)->assertOk();
        $this->assertSame('29.70', $evento->fresh()->movimientoTarjeta->monto);
        $this->assertSame([$this->user->name => 12.1, 'Ana' => 8.8, 'Beto' => 8.8, 'María' => 0.0], $this->totales($evento));
        $this->assertSame(['8.80', '8.80'], Deuda::orderBy('id')->pluck('monto')->all());
        $this->assertSame(4, $evento->participantes()->count()); // no se duplicaron participantes ni contactos
        $this->assertSame(3, $this->user->contactos()->count());

        // La deuda de un evento no se borra desde el contacto
        $this->deleteJson(route('deudas.destroy', $ana->deuda_id))->assertUnprocessable();
    }

    public function test_lo_cobrado_a_los_contactos_deja_de_contar_en_la_categoria(): void
    {
        $compromisos = app(CompromisoService::class);
        $compromisos->crearRecurrente($this->user, ['descripcion' => 'Salidas', 'monto' => 100, 'medio_pago' => 'efectivo', 'categoria_personal_id' => $this->comida->id,
            'es_presupuesto' => true, 'frecuencia' => 'mensual', 'dia_pago' => 25, 'fecha_inicio' => '2026-10-23']);
        $compromisos->sincronizar($this->user);
        $presupuesto = $this->user->compromisos()->where('es_presupuesto', true)->firstOrFail();
        $presupuestos = app(PresupuestoService::class);
        $gastoDelCiclo = fn () => round((float) app(DashboardService::class)->movimientosDeGasto($this->user, Carbon::parse('2026-10-23'), Carbon::parse('2026-11-22'))->sum('monto'), 2);

        // Mientras Ana y Beto no pagan, la cuenta completa ($26.40) descuenta el presupuesto
        $evento = $this->crear();
        $this->assertSame(26.4, $presupuestos->gastado($presupuesto->fresh()));
        $this->assertSame('73.60', $presupuesto->fresh()->saldo_pendiente);

        // Ana paga sus $7.70 al día siguiente: ya solo cuentan $18.70; la tarjeta sigue con la compra completa
        Carbon::setTestNow('2026-10-31 09:00:00');
        $ana = $evento->participantes->firstWhere(fn ($p) => $p->contacto?->nombre === 'Ana');
        $this->postJson(route('eventos.cobro.store', [$evento, $ana]), ['monto' => '7.70', 'fecha' => '31/10/2026', 'destino' => 'efectivo'])->assertOk();
        $this->assertSame(18.7, $presupuestos->gastado($presupuesto->fresh()));
        $this->assertSame('81.30', $presupuesto->fresh()->saldo_pendiente);
        $this->assertSame(18.7, $gastoDelCiclo());
        $this->assertSame('26.40', $evento->fresh()->movimientoTarjeta->monto);
        $this->get(route('compromisos.show', $presupuesto))->assertOk()->assertSee('7.70 ya te pagaron');

        // Si se elimina el cobro, vuelve a contar completo
        $this->deleteJson(route('deuda-pagos.destroy', $ana->deuda->pagos()->firstOrFail()))->assertOk();
        $this->assertSame(26.4, $presupuestos->gastado($presupuesto->fresh()));
        $this->assertSame('73.60', $presupuesto->fresh()->saldo_pendiente);
    }

    public function test_si_pago_otra_persona_solo_se_marca_quien_ya_le_pago(): void
    {
        app(MovimientoEfectivoService::class)->registrar($this->user, ['tipo' => 'ingreso', 'descripcion' => 'Sueldo', 'monto' => 100, 'fecha' => '2026-10-30',
            'categoria_personal_id' => $this->user->categoriasPersonales()->create(['nombre' => 'Sueldo', 'tipo' => 'ingreso', 'activo' => true, 'color' => '#10B981'])->id]);
        $evento = $this->crear(['pagador' => 1, 'origen' => null]); // pagó Ana
        $this->assertNull($evento->movimiento());
        $this->assertSame(0, Deuda::count());
        $yo = $evento->participantes->firstWhere('user_id', $this->user->id);

        // Le pagué mi parte a Ana en efectivo: se registra el egreso
        $this->postJson(route('eventos.pagado.store', [$evento, $yo]), ['fecha' => '30/10/2026', 'origen' => 'efectivo', 'categoria_personal_id' => $this->comida->id])->assertOk();
        $egreso = $yo->fresh()->movimientoEfectivo;
        $this->assertSame(['egreso', '11.00', 'Cumpleaños de María: mi parte a Ana'], [$egreso->tipo, $egreso->monto, $egreso->descripcion]);
        $this->assertSame('pagado', app(EventoService::class)->resumen($evento->fresh())['participantes'][$yo->id]['estado']);

        // Beto le pagó a Ana: solo se marca
        $beto = $evento->participantes->firstWhere(fn ($p) => $p->contacto?->nombre === 'Beto');
        $this->postJson(route('eventos.pagado.store', [$evento, $beto]), ['fecha' => '30/10/2026'])->assertOk();
        $this->assertNotNull($beto->fresh()->fecha_pago);

        // No se puede cambiar quién pagó con pagos marcados; al quitar el mío se borra su egreso
        $this->putJson(route('eventos.update', $evento), $this->datos())->assertUnprocessable()->assertJsonValidationErrors('pagador');
        $this->deleteJson(route('eventos.pagado.destroy', [$evento, $yo]))->assertOk();
        $this->assertNull($yo->fresh()->fecha_pago);
        $this->assertSame(0, MovimientoEfectivo::where('tipo', 'egreso')->count());
    }

    /**
     * Pagó Ana (de fuera del hogar): lo que nos toca a mí ($11.00) y a Stef ($7.70, del hogar) es un compromiso con Ana
     * ($18.70). Lo de Beto no es asunto del hogar. Al marcar que le pagamos, el compromiso baja; pagarlo lo marca en el evento.
     */
    public function test_si_pago_alguien_de_fuera_la_parte_del_hogar_es_un_compromiso(): void
    {
        $stef = User::factory()->create(['name' => 'Stef']);
        $stef->forceFill(['hogar_id' => $this->user->hogar_id])->save();
        app(MovimientoEfectivoService::class)->registrar($this->user, ['tipo' => 'ingreso', 'descripcion' => 'Sueldo', 'monto' => 100, 'fecha' => '2026-10-30',
            'categoria_personal_id' => $this->user->categoriasPersonales()->create(['nombre' => 'Sueldo', 'tipo' => 'ingreso', 'activo' => true, 'color' => '#10B981'])->id]);
        $participantes = [['quien' => 'miembro:'.$this->user->id], ['quien' => 'nuevo:Ana'], ['quien' => 'miembro:'.$stef->id], ['quien' => 'nuevo:María', 'es_festejado' => true], ['quien' => 'nuevo:Beto']];
        $consumos = $this->datos()['consumos'];
        foreach ($consumos as &$c) {
            $c['cantidades'][] = 0;
        }
        $consumos[0]['cantidades'][4] = 1; // Beto pidió unas pupusas
        $evento = $this->crear(['pagador' => 1, 'origen' => null, 'participantes' => $participantes, 'consumos' => $consumos]);
        $totales = $this->totales($evento);
        [$yo, , $deStef] = $evento->participantes->all();

        $compromiso = Compromiso::where('evento_id', $evento->id)->sole();
        $nuestra = round($totales[$this->user->name] + $totales['Stef'], 2);
        $this->assertSame(['Cumpleaños de María: nuestra parte a Ana', (string) number_format($nuestra, 2, '.', ''), 'pendiente'], [$compromiso->descripcion, $compromiso->monto, $compromiso->estado]);
        $this->assertSame($evento->pagador()->contacto_id, $compromiso->contacto_id);

        // Le pagué mi parte a Ana: el compromiso baja
        $this->postJson(route('eventos.pagado.store', [$evento, $yo]), ['fecha' => '30/10/2026', 'origen' => 'efectivo', 'categoria_personal_id' => $this->comida->id])->assertOk();
        $this->assertSame([number_format($totales['Stef'], 2, '.', ''), 'pendiente', $this->comida->id], [$compromiso->fresh()->saldo_pendiente, $compromiso->fresh()->estado, $compromiso->fresh()->categoria_personal_id]);

        // Desde Compromisos no se edita ni se cancela; se paga el total pendiente y Stef queda pagada en el evento
        $this->putJson(route('compromisos.update', $compromiso), ['descripcion' => 'Otra', 'monto' => '5', 'tipo' => 'unico'])->assertUnprocessable();
        $this->deleteJson(route('compromisos.destroy', $compromiso))->assertUnprocessable()->assertJsonPath('errors.monto.0', 'Este compromiso es del evento «Cumpleaños de María»: se modifica desde el evento.');
        $pago = ['origen' => 'efectivo', 'fecha' => '2026-10-30', 'descripcion' => 'Pago a Ana', 'categoria_personal_id' => $this->comida->id];
        $this->postJson(route('compromisos.pagar.store', $compromiso), $pago + ['monto' => '1.00'])->assertUnprocessable()->assertJsonValidationErrors('monto');
        $this->postJson(route('compromisos.pagar.store', $compromiso), $pago + ['monto' => number_format($totales['Stef'], 2, '.', '')])->assertOk();
        $this->assertNotNull($deStef->fresh()->fecha_pago);
        $this->assertSame([$stef->id, number_format($totales['Stef'], 2, '.', '')], [$deStef->fresh()->movimientoEfectivo->user_id, $deStef->fresh()->movimientoEfectivo->monto]);
        $this->assertSame(['pagado', '0.00'], [$compromiso->fresh()->estado, $compromiso->fresh()->saldo_pendiente]);
        $this->assertSame('pagado', app(EventoService::class)->resumen($evento->fresh())['participantes'][$deStef->id]['estado']);
        $this->get(route('compromisos.show', $compromiso))->assertOk()->assertSee('Cumpleaños de María: mi parte a Ana')->assertSee(route('eventos.show', $evento));

        // Si quito el pago de Stef, vuelve a quedar pendiente lo suyo; al eliminar el evento se va el compromiso
        $this->deleteJson(route('eventos.pagado.destroy', [$evento, $deStef]))->assertOk();
        $this->assertSame([number_format($totales['Stef'], 2, '.', ''), 'pendiente'], [$compromiso->fresh()->saldo_pendiente, $compromiso->fresh()->estado]);
        $this->deleteJson(route('eventos.destroy', $evento))->assertOk();
        $this->assertSame(0, Compromiso::count());

        // Si paga el hogar, no hay compromiso (los contactos nos deben)
        $this->crear();
        $this->assertSame(0, Compromiso::count());
    }

    public function test_los_centavos_no_se_pierden(): void
    {
        $servicio = app(EventoService::class);
        $this->assertSame([1 => 334, 2 => 333, 3 => 333], $servicio->repartir(1000, [1 => 1, 2 => 1, 3 => 1]));
        $this->assertSame([1 => 67, 2 => 33], $servicio->repartir(100, [1 => 2, 2 => 1]));

        // Una propina fija se divide entre todos
        $evento = $this->crear(['propina_tipo' => 'monto', 'propina_valor' => '1.00', 'participantes' => [['quien' => 'miembro:'.$this->user->id], ['quien' => 'nuevo:Ana'], ['quien' => 'nuevo:Beto']],
            'consumos' => [['descripcion' => 'Refresco', 'precio' => '1.00', 'cantidades' => [1, 1, 1]], ['descripcion' => 'Nachos', 'precio' => '6.00', 'cantidades' => [1, 0, 0]]]]);
        $this->assertSame([7.34, 1.33, 1.33], array_values($this->totales($evento)));
    }

    /** Una bandeja de $55 de la que comimos todos: su precio se divide entre quienes comieron, según sus porciones. */
    public function test_producto_compartido_se_divide_entre_quienes_comieron(): void
    {
        $tres = [['quien' => 'miembro:'.$this->user->id], ['quien' => 'nuevo:Ana'], ['quien' => 'nuevo:Beto']];
        $evento = $this->crear(['propina_tipo' => 'ninguna', 'participantes' => $tres, 'consumos' => [
            ['descripcion' => 'Bandeja', 'precio' => '55.00', 'compartido' => '1', 'cantidades' => [1, 1, 1]],
            ['descripcion' => 'Refresco', 'precio' => '1.50', 'cantidades' => [1, 2, 0]],
        ]]);
        $this->assertSame([18.34 + 1.5, 18.33 + 3.0, 18.33], array_values($this->totales($evento)));
        $bandeja = $evento->consumos()->with('participantes')->first();
        $this->assertTrue($bandeja->compartido);
        $this->assertSame(55.0, $bandeja->total()); // el precio completo, no 3 × $55
        $resumen = app(EventoService::class)->resumen($evento);
        $this->assertSame(59.5, $resumen['total']);
        $this->assertSame(55.0, round(array_sum($resumen['celdas'][$bandeja->id]), 2));

        // Porciones: Ana comió el doble; con propina del 10 % sobre el consumo de cada uno
        $evento = $this->crear(['participantes' => $tres, 'consumos' => [['descripcion' => 'Bandeja', 'precio' => '55.00', 'compartido' => true, 'cantidades' => [1, 2, 1]]]]);
        $this->assertSame([15.13, 30.25, 15.12], array_values($this->totales($evento)));
        $this->assertSame(60.5, round(array_sum($this->totales($evento)), 2));

        // Solo comieron dos: el tercero no paga nada de la bandeja
        $evento = $this->crear(['propina_tipo' => 'ninguna', 'participantes' => $tres, 'consumos' => [['descripcion' => 'Bandeja', 'precio' => '55.00', 'compartido' => true, 'cantidades' => [1, 0, 1]]]]);
        $this->assertSame([27.5, 0.0, 27.5], array_values($this->totales($evento)));
        $this->get(route('eventos.show', $evento))->assertOk()->assertSee('Compartido')->assertSee('27.50');

        $this->postJson(route('eventos.store'), $this->datos(['participantes' => $tres, 'consumos' => [['descripcion' => 'Bandeja', 'precio' => '55.00', 'compartido' => true, 'cantidades' => [0, 0, 0]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('consumos.0.cantidades');
    }

    /** La cuenta de la hoja de cálculo del autor: 10 personas, Rocío cumpleañera, 10 % de propina; cuadra en $102.91. */
    public function test_la_cuenta_de_la_hoja_de_calculo(): void
    {
        $personas = ['Rocio', 'Juan Carlos', 'Sergio', 'Ever', 'Eduardo', 'Samuel', 'Charlie', 'Joel', 'Alvarenga', 'Mayra'];
        $participantes = array_map(fn ($n) => ['quien' => $n === 'Charlie' ? 'miembro:'.$this->user->id : "nuevo:{$n}", 'es_festejado' => $n === 'Rocio'], $personas);
        $pidio = fn (array $quienes) => array_map(fn ($n) => in_array($n, $quienes, true) ? 1 : 0, $personas);
        $evento = $this->crear(['nombre' => 'Cumpleaños de Rocío', 'participantes' => $participantes, 'pagador' => 6, 'consumos' => [
            ['descripcion' => 'Tacos Chicharrón', 'precio' => '6.95', 'cantidades' => $pidio(['Juan Carlos', 'Samuel', 'Charlie', 'Mayra'])],
            ['descripcion' => 'Tacos de Asada', 'precio' => '6.95', 'cantidades' => $pidio(['Alvarenga'])],
            ['descripcion' => 'Torta de Asada', 'precio' => '7.95', 'cantidades' => $pidio(['Sergio', 'Ever'])],
            ['descripcion' => 'Tacos de Cochinilla Pibil', 'precio' => '6.95', 'cantidades' => $pidio(['Eduardo'])],
            ['descripcion' => 'Gringa al Pastor', 'precio' => '7.50', 'cantidades' => $pidio(['Rocio'])],
            ['descripcion' => 'Tacos al Pastor', 'precio' => '6.95', 'cantidades' => $pidio(['Joel'])],
            ['descripcion' => 'Suprema', 'precio' => '2.50', 'cantidades' => $pidio(['Rocio', 'Mayra'])],
            ['descripcion' => 'Pilsener', 'precio' => '2.00', 'cantidades' => $pidio(['Juan Carlos', 'Sergio', 'Samuel', 'Charlie'])],
            ['descripcion' => 'Refresco', 'precio' => '2.00', 'cantidades' => $pidio(['Ever', 'Joel', 'Alvarenga'])],
            ['descripcion' => 'Corona', 'precio' => '2.50', 'cantidades' => $pidio(['Eduardo'])],
        ]]);

        $resumen = app(EventoService::class)->resumen($evento);
        $this->assertSame([93.55, 9.36, 102.91], [$resumen['subtotal'], $resumen['propina'], $resumen['total']]);
        $totales = $this->totales($evento);
        $this->assertSame(102.91, round(array_sum($totales), 2));
        $this->assertSame(0.0, $totales['Rocio']);
        // Como en la hoja (que redondea cada celda): 11.07, 12.17, 11.62… con diferencias de un centavo para que cuadre
        foreach (['Juan Carlos' => 11.07, 'Sergio' => 12.17, 'Ever' => 12.17, 'Eduardo' => 11.62, 'Samuel' => 11.07, 'Joel' => 11.07, 'Alvarenga' => 11.07, 'Mayra' => 11.62] as $n => $hoja) {
            $this->assertEqualsWithDelta($hoja, $totales[$n], 0.011, $n);
        }
        $this->assertEqualsWithDelta(11.07, $totales[$this->user->name], 0.011);
        // Lo de Rocío ($11.00 con su propina) se reparte entre los otros nueve
        $this->assertSame(11.0, round(collect($resumen['participantes'])->sum('festejo'), 2));
    }

    public function test_foto_de_la_cuenta_en_la_imagen_y_por_api(): void
    {
        Storage::fake('local');
        $evento = $this->crear(['foto' => UploadedFile::fake()->image('cuenta.jpg', 600, 900)]);
        $this->assertNotNull($evento->foto);
        Storage::disk('local')->assertExists($evento->foto);
        $this->get(route('eventos.foto', $evento))->assertOk();
        $this->get(route('eventos.show', $evento))->assertSee('Foto de la cuenta');
        $png = $this->get(route('eventos.imagen', $evento))->assertOk()->getContent();
        $this->assertGreaterThan(900, getimagesizefromstring($png)[1]); // la foto va debajo de la tabla

        // Quitarla al editar; subirla y quitarla por la API
        $this->putJson(route('eventos.update', $evento), $this->datos(['quitar_foto' => '1']))->assertOk();
        $this->assertNull($evento->fresh()->foto);
        Sanctum::actingAs($this->user);
        $this->post("/api/eventos/{$evento->id}/foto", ['foto' => UploadedFile::fake()->image('cuenta.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.foto_url', route('api.eventos.foto', [$evento->id, 'v' => $evento->fresh()->versionFoto()]));
        $this->deleteJson("/api/eventos/{$evento->id}/foto")->assertOk()->assertJsonPath('data.foto_url', null);
        $this->assertSame([], Storage::disk('local')->allFiles('eventos'));
    }

    public function test_eliminar_quita_su_pago_y_sus_deudas_salvo_que_haya_cobros(): void
    {
        $evento = $this->crear();
        $ana = $evento->participantes->firstWhere(fn ($p) => $p->contacto?->nombre === 'Ana');
        $this->postJson(route('eventos.cobro.store', [$evento, $ana]), ['monto' => '5', 'fecha' => '30/10/2026', 'destino' => 'ninguno'])->assertOk();

        $this->deleteJson(route('eventos.destroy', $evento))->assertUnprocessable();
        $ana->deuda->pagos()->delete();
        $this->deleteJson(route('eventos.destroy', $evento))->assertOk();

        $this->assertSame([0, 0, 0], [Evento::count(), Deuda::count(), $this->tarjeta->movimientos()->count()]);
        $this->assertSame(1000.0, app(TarjetaService::class)->disponible($this->tarjeta));
    }

    public function test_validaciones(): void
    {
        $todosFestejados = $this->datos(['participantes' => [['quien' => 'miembro:'.$this->user->id, 'es_festejado' => true]], 'consumos' => [['descripcion' => 'Café', 'precio' => '3', 'cantidades' => [1]]]]);
        $this->postJson(route('eventos.store'), $todosFestejados)->assertUnprocessable()->assertJsonValidationErrors('participantes');
        $this->postJson(route('eventos.store'), $this->datos(['categoria_personal_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('categoria_personal_id');
        $repetido = $this->datos(['participantes' => [['quien' => 'miembro:'.$this->user->id], ['quien' => 'miembro:'.$this->user->id]], 'consumos' => [['descripcion' => 'Café', 'precio' => '3', 'cantidades' => [1, 1]]]]);
        $this->postJson(route('eventos.store'), $repetido)->assertUnprocessable()->assertJsonValidationErrors('participantes.1.quien');
        $this->postJson(route('eventos.store'), $this->datos(['consumos' => [['descripcion' => 'Café', 'precio' => '3', 'cantidades' => [9 => 1]]]]))->assertUnprocessable()->assertJsonValidationErrors('consumos.0.cantidades');
        $this->postJson(route('eventos.store'), $this->datos(['consumos' => [['descripcion' => 'Café', 'precio' => '3', 'cantidades' => [0, 0, 0, 0]]]]))->assertUnprocessable()->assertJsonValidationErrors('consumos.0.cantidades');
        $this->assertSame(0, Evento::count());
    }

    public function test_pantallas_imagen_y_otro_hogar(): void
    {
        $evento = $this->crear();
        $this->get(route('eventos.index'))->assertOk()->assertSee('Cumpleaños de María')->assertSee('Falta cobrar $ 15.40');
        $this->get(route('eventos.create'))->assertOk();
        $this->get(route('eventos.edit', $evento))->assertOk();
        $this->get(route('eventos.show', $evento))->assertOk()->assertSee('Festejado')->assertSee('$ 26.40');
        $ana = $evento->participantes->firstWhere(fn ($p) => $p->contacto?->nombre === 'Ana');
        $this->get(route('eventos.cobro.create', [$evento, $ana]))->assertOk()->assertSee('Cobrar a Ana');

        $imagen = $this->get(route('eventos.imagen', $evento))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame("\x89PNG", substr($imagen->getContent(), 0, 4));

        $otro = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed' => true]);
        $otro->givePermissionTo('eventos.view');
        $this->actingAs($otro)->get(route('eventos.show', $evento))->assertNotFound();
    }

    /** Pedido de Uber Eats: envío y servicio ($2.00) como cargos y $9.55 de promociones repartidas: cuadra en $41.90. */
    public function test_promocion_repartida_entre_todos_o_a_cada_persona(): void
    {
        $cinco = [['quien' => 'miembro:'.$this->user->id], ['quien' => 'nuevo:Ana'], ['quien' => 'nuevo:Beto'], ['quien' => 'nuevo:Xiomara'], ['quien' => 'nuevo:David']];
        $consumos = [
            ['descripcion' => 'King fest', 'precio' => '44.80', 'compartido' => true, 'cantidades' => [1, 1, 1, 1, 1]],
            ['descripcion' => 'Papa twister', 'precio' => '2.15', 'cantidades' => [0, 0, 0, 1, 0]],
            ['descripcion' => 'Churros', 'precio' => '2.50', 'cantidades' => [1, 0, 0, 0, 0]],
        ];
        $evento = $this->crear(['propina_tipo' => 'ninguna', 'cargos_valor' => '2.00', 'promocion_tipo' => 'todos', 'promocion_valor' => '9.55', 'participantes' => $cinco, 'consumos' => $consumos]);
        $resumen = app(EventoService::class)->resumen($evento);
        $this->assertSame([49.45, 0.0, 2.0, 9.55, 41.9], [$resumen['subtotal'], $resumen['propina'], $resumen['cargos'], $resumen['promocion'], $resumen['total']]);
        $this->assertSame([0.4, 0.4, 0.4, 0.4, 0.4], array_values(array_column($resumen['participantes'], 'cargos')));
        // El mismo porcentaje de descuento para todos: $9.55 / $49.45 = 19.31 %
        $this->assertSame([
            'Cargos (envío y servicio): $ 2.00 entre 5 personas = $ 0.40 a cada uno.',
            'Promoción: $ 9.55 de descuento sobre $ 49.45 de consumo = 19.31 %. A cada uno se le descuenta ese mismo porcentaje de lo que consumió (ej. '.$this->user->name.': $ 11.46 × 19.31 % = $ 2.21).',
        ], app(EventoService::class)->explicacion($evento, $resumen));
        // Según lo que consumió cada uno: quien pidió churros o papas recibe un poco más de descuento
        $this->assertSame([2.21, 1.73, 1.73, 2.15, 1.73], array_values(array_column($resumen['participantes'], 'promocion')));
        $this->assertSame([9.65, 7.63, 7.63, 9.36, 7.63], array_values($this->totales($evento)));
        $this->assertSame('41.90', $evento->movimientoTarjeta->monto); // lo que de verdad se pagó
        $this->get(route('eventos.show', $evento))->assertOk()->assertSee('Promoción')->assertSee('9.55')->assertSee('Cargos')->assertSee('19.31 %');
        $this->get(route('eventos.imagen', $evento))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('eventos.edit', $evento))->assertOk()->assertSee('Repartida entre todos')->assertSee('promocion_valor\u0022:\u00229.55', false);

        // Solo a algunas personas: lo de cada una
        $personas = $cinco;
        $personas[1]['promocion'] = '3.00';
        $personas[3]['promocion'] = '1.50';
        $this->putJson(route('eventos.update', $evento), $this->datos(['propina_tipo' => 'ninguna', 'cargos_valor' => '', 'promocion_tipo' => 'personas', 'participantes' => $personas, 'consumos' => $consumos]))->assertOk();
        $this->assertSame([11.46, 5.96, 8.96, 9.61, 8.96], array_values($this->totales($evento)));
        $this->assertSame('44.95', $evento->fresh()->movimientoTarjeta->monto);

        // Lo de un festejado ya va con su descuento
        $personas[2]['es_festejado'] = true;
        $personas[2]['promocion'] = '0.96';
        $this->putJson(route('eventos.update', $evento), $this->datos(['propina_tipo' => 'ninguna', 'cargos_valor' => '', 'promocion_tipo' => 'personas', 'participantes' => $personas, 'consumos' => $consumos]))->assertOk();
        $this->assertSame([13.46, 7.96, 0.0, 11.61, 10.96], array_values($this->totales($evento)));

        // Si no se envía (apps que aún no la conocen), se conserva
        $this->putJson(route('eventos.update', $evento), $this->datos(['propina_tipo' => 'ninguna', 'participantes' => $cinco, 'consumos' => $consumos]))->assertOk();
        $this->assertSame(['personas', '3.00'], [$evento->fresh()->promocion_tipo, $evento->fresh()->participantes[1]->promocion]);
        $this->assertSame(43.99, app(EventoService::class)->resumen($evento->fresh())['total']);

        // No puede ser mayor que la cuenta ni que lo de cada persona
        $this->putJson(route('eventos.update', $evento), $this->datos(['propina_tipo' => 'ninguna', 'promocion_tipo' => 'todos', 'promocion_valor' => '60.00', 'participantes' => $cinco, 'consumos' => $consumos]))
            ->assertUnprocessable()->assertJsonValidationErrors('promocion_valor');
        $personas[1]['promocion'] = '9.00';
        $this->putJson(route('eventos.update', $evento), $this->datos(['propina_tipo' => 'ninguna', 'cargos_valor' => '', 'promocion_tipo' => 'personas', 'participantes' => $personas, 'consumos' => $consumos]))
            ->assertUnprocessable()->assertJsonValidationErrors('participantes.1.promocion');
        $this->postJson(route('eventos.store'), $this->datos(['promocion_tipo' => 'todos']))->assertUnprocessable()->assertJsonValidationErrors('promocion_valor');
        $this->assertSame(43.99, app(EventoService::class)->resumen($evento->fresh())['total']); // nada cambió

        Sanctum::actingAs($this->user);
        $this->getJson("/api/eventos/{$evento->id}")->assertOk()->assertJsonPath('data.promocion_tipo', 'personas')
            ->assertJsonPath('data.promocion', '5.46')->assertJsonPath('data.explicacion.0', 'Promoción: $ 5.46 de descuento, aplicado solo a algunas personas (columna Promoción).')->assertJsonPath('data.participantes.1.promocion', '3.00');
    }

    public function test_api(): void
    {
        Sanctum::actingAs($this->user);
        $this->getJson('/api/eventos/opciones')->assertOk()->assertJsonPath('data.participantes.0.valor', 'miembro:'.$this->user->id);

        $id = $this->postJson('/api/eventos', $this->datos(['fecha' => '2026-10-30']))->assertCreated()
            ->assertJsonPath('data.total', '26.40')->assertJsonPath('data.por_cobrar', '15.40')
            ->assertJsonPath('data.participantes.3.estado', 'festejado')->assertJsonPath('data.consumos.0.cantidades', [1, 1, 1, 0])
            ->assertJsonPath('data.origen_valor', 'tarjeta:'.$this->tarjeta->id)->json('data.id');
        $ana = $this->getJson("/api/eventos/{$id}")->assertOk()->json('data.participantes.1');

        $this->postJson("/api/eventos/{$id}/participantes/{$ana['id']}/cobro", ['monto' => '7.70', 'fecha' => '2026-10-30', 'destino' => 'efectivo'])->assertOk()
            ->assertJsonPath('data.participantes.1.estado', 'pagado')->assertJsonPath('data.por_cobrar', '7.70');
        $this->get("/api/eventos/{$id}/imagen")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson('/api/eventos')->assertOk()->assertJsonCount(1, 'data');

        // Producto compartido: el precio completo dividido entre quienes comieron
        $this->postJson('/api/eventos', $this->datos(['propina_tipo' => 'ninguna', 'participantes' => [['quien' => 'miembro:'.$this->user->id], ['quien' => 'nuevo:Ana'], ['quien' => 'nuevo:Beto']],
            'consumos' => [['descripcion' => 'Bandeja', 'precio' => '55.00', 'compartido' => true, 'cantidades' => [1, 1, 1]]]]))->assertCreated()
            ->assertJsonPath('data.total', '55.00')->assertJsonPath('data.consumos.0.compartido', true)->assertJsonPath('data.consumos.0.total', '55.00')
            ->assertJsonPath('data.consumos.0.montos', ['18.34', '18.33', '18.33'])->assertJsonPath('data.participantes.1.detalle.0.compartido', true);
    }
}
