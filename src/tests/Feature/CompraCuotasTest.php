<?php

namespace Tests\Feature;

use App\Models\Catalogos\TipoContacto;
use App\Models\Compromiso;
use App\Models\Contacto;
use App\Models\Cuenta;
use App\Models\Deuda;
use App\Models\MovimientoTarjeta;
use App\Models\TarjetaCredito;
use App\Models\TipoCuenta;
use App\Models\User;
use App\Services\CompraCuotasService;
use App\Services\CuentaService;
use App\Services\DeudorService;
use App\Services\TarjetaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Caso real: la refri que se compró para Aquino con la Cuscatlán (36 cuotas de $8.86) se registró a medio plan, de la
 * cuota 19 a la 36 ($159.52). Aquino ya había adelantado las cuotas 33 a 36 y $7.76 de la 32. El 23/11 pagó $54:
 * $8.86 de la cuota 19, $5 de una camiseta y $35.67 de una compra con la Credisiman; los $4.47 que sobran completan
 * la cuota 32 y abonan la 31 (la última cuota del banco es de $8.90, así que a la 32 le faltaban $1.14 y no $1.10). En la tarjeta se sigue pagando cuota por cuota.
 */
class CompraCuotasTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Contacto $aquino;

    private TarjetaCredito $tarjeta;

    private Cuenta $cuenta;

    private MovimientoTarjeta $refri;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hoy('2026-09-24');
        $this->user = User::factory()->create(['email_verified_at' => now(), 'fecha_corte_dia' => 25, 'zona_horaria' => 'America/El_Salvador', 'onboarding_completed' => true]);
        foreach (['deudores', 'contactos', 'cuentas', 'tarjetas', 'efectivo'] as $modulo) {
            foreach (['view', 'create', 'edit', 'delete'] as $accion) {
                $this->user->givePermissionTo(Permission::firstOrCreate(['name' => "{$modulo}.{$accion}", 'guard_name' => 'web']));
            }
        }
        $this->aquino = $this->user->contactos()->create(['nombre' => 'Aquino', 'tipo_contacto_id' => TipoContacto::where('nombre', 'Persona')->value('id')]);
        $this->tarjeta = $this->user->tarjetasCredito()->create(['nombre' => 'Cuscatlan Stef', 'limite_credito' => 3900, 'dia_corte' => 23, 'dia_pago' => 17, 'fecha_registro' => '2026-09-24', 'color' => '#1D4ED8']);
        $this->cuenta = $this->user->cuentas()->create(['nombre' => 'Agrícola', 'tipo_cuenta_id' => TipoCuenta::create(['nombre' => 'Ahorro', 'activo' => true])->id, 'saldo_inicial' => 1000, 'fecha_inicial' => '2026-09-01']);
        $this->refri = $this->tarjetas()->registrarMovimiento($this->tarjeta, ['tipo' => 'compra', 'descripcion' => 'Refri de Aquino', 'monto' => '159.52', 'fecha' => '2026-09-24', 'cuotas' => 18]);
        $this->servicio()->actualizarPlan($this->refri, ['cuotas_previas' => 18, 'plazo_original' => 36, 'monto_original' => '319.00']);

        $this->hoy('2026-11-25');
        $this->tarjetas()->generarEstados($this->tarjeta); // cortes del 23/10 (cuota 19) y del 23/11 (cuota 20)
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hoy(string $fecha): void
    {
        Carbon::setTestNow($fecha.' 15:00:00');
    }

    private function servicio(): CompraCuotasService
    {
        return app(CompraCuotasService::class);
    }

    private function tarjetas(): TarjetaService
    {
        return app(TarjetaService::class);
    }

    private function deudas(): DeudorService
    {
        return app(DeudorService::class);
    }

    private function pagarCorte(string $fecha): void
    {
        $compromiso = Compromiso::where('tarjeta_credito_id', $this->tarjeta->id)->whereHas('estadoCuenta', fn ($q) => $q->whereDate('fecha_corte', $fecha))->firstOrFail();
        app(CuentaService::class)->registrarMovimiento($this->cuenta, ['tipo' => 'egreso', 'descripcion' => 'Pago Cuscatlán', 'monto' => $compromiso->saldo_pendiente, 'fecha' => '2026-11-17', 'compromiso_id' => $compromiso->id]);
    }

    /** La refri como deuda de Aquino, con sus adelantos de antes (solo anotados: el dinero ya estaba en la cuenta). */
    private function deudaRefri(): Deuda
    {
        $deuda = $this->deudas()->vincularMovimiento($this->user, $this->refri, $this->aquino, ['descripcion' => 'Refri', 'monto' => '159.52']);
        $this->deudas()->registrarPago($this->user, $this->aquino, ['monto' => '43.20', 'fecha' => '2026-10-01', 'destino' => 'ninguno', 'deuda_id' => $deuda->id]);

        return $deuda;
    }

    private function cuota(Deuda $deuda, int $numero): array
    {
        return collect($this->deudas()->cuotas($deuda->fresh(), Carbon::parse('2026-11-25')))->firstWhere('numero', $numero);
    }

    public function test_el_plan_de_una_compra_registrada_a_medio_plan(): void
    {
        $this->pagarCorte('2026-10-23');
        $plan = $this->servicio()->plan($this->refri->fresh());

        $this->assertSame([319.0, 36, 18, 159.48], [$plan['total'], $plan['plazo'], $plan['previas'], $plan['pagado_antes']]);
        $this->assertSame([168.34, 150.66, 8.86, 141.80], [$plan['pagado'], $plan['debo'], $plan['facturado_pendiente'], $plan['por_facturar']]);
        $this->assertSame([19, 20], [$plan['pagadas'], $plan['facturadas']]);
        $this->assertSame([19, CompraCuotasService::PAGADA, '2026-10-23', '2026-11-17'], [$plan['cuotas'][0]['numero'], $plan['cuotas'][0]['estado'], $plan['cuotas'][0]['fecha_corte'], $plan['cuotas'][0]['fecha_limite']]);
        $this->assertSame([20, CompraCuotasService::FACTURADA], [$plan['proxima']['numero'], $plan['proxima']['estado']]);
        // Las que faltan, una por corte; la última absorbe los centavos y se paga en abril de 2028
        $this->assertSame([21, CompraCuotasService::POR_FACTURAR, '2026-12-23', '2027-01-17'], [$plan['cuotas'][2]['numero'], $plan['cuotas'][2]['estado'], $plan['cuotas'][2]['fecha_corte'], $plan['cuotas'][2]['fecha_limite']]);
        $this->assertSame([36, 8.90, '2028-03-23'], [$plan['cuotas'][17]['numero'], $plan['cuotas'][17]['monto'], $plan['cuotas'][17]['fecha_corte']]);
        $this->assertSame('2028-04-17', $plan['termina']);
    }

    public function test_el_plan_valida_el_plazo_y_el_monto_original(): void
    {
        $this->expectException(ValidationException::class);
        $this->servicio()->actualizarPlan($this->refri, ['cuotas_previas' => 20, 'plazo_original' => 36]); // 20 + 18 > 36
    }

    public function test_un_pago_cubre_lo_vencido_y_lo_que_sobra_adelanta_las_ultimas_cuotas(): void
    {
        $refri = $this->deudaRefri();
        // La última cuota del banco es de $8.90 (absorbe los centavos): los $43.20 cubren de la 36 a la 33 y dejan $7.72 en la 32
        $this->assertSame(['adelantada', 7.72], [$this->cuota($refri, 33)['estado'], $this->cuota($refri, 32)['pagado']]);
        $this->hoy('2026-10-19');
        $camiseta = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Camiseta', 'monto' => '5.00', 'fecha' => '2026-10-19', 'origen' => 'ninguno']);
        $this->hoy('2026-11-02');
        $credisiman = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Compra con la Credisiman', 'monto' => '35.67', 'fecha' => '2026-11-02', 'origen' => 'ninguno']);
        $this->hoy('2026-11-25');

        // Al 23/11 venció la cuota 19 (se pagaba el 17/11); la 20 se paga hasta el 17/12
        $this->assertSame(8.86, $this->deudas()->vencido($refri->fresh(), Carbon::parse('2026-11-23')));

        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '54.00', 'fecha' => '2026-11-23', 'destino' => 'cuenta:'.$this->cuenta->id,
        ])->assertOk()->assertJsonPath('message', 'Pago repartido: Refri: $ 8.86; Camiseta: $ 5.00; Compra con la Credisiman: $ 35.67; Refri: $ 4.47 (adelanto a las últimas cuotas).');

        $this->assertSame(1054.0, app(CuentaService::class)->saldo($this->cuenta)); // un solo ingreso de $54
        $this->assertSame([0.0, 0.0], [$camiseta->fresh()->pendiente(), $credisiman->fresh()->pendiente()]);
        $this->assertSame([CompraCuotasService::PAGADA, 8.86], [$this->cuota($refri, 19)['estado'], $this->cuota($refri, 19)['pagado']]);
        $this->assertSame(['por_vencer', 0.0], [$this->cuota($refri, 20)['estado'], $this->cuota($refri, 20)['pagado']]);
        $this->assertSame(['parcial', 3.33], [$this->cuota($refri, 31)['estado'], $this->cuota($refri, 31)['pagado']]);
        $this->assertSame(['adelantada', 8.86], [$this->cuota($refri, 32)['estado'], $this->cuota($refri, 32)['pagado']]);
        $this->assertSame(['adelantada', 8.90], [$this->cuota($refri, 36)['estado'], $this->cuota($refri, 36)['pagado']]);
        $this->assertSame(102.99, $refri->fresh()->pendiente()); // 159.52 − 8.86 − 43.20 − 4.47

        // La tarjeta no cambia: se sigue pagando cuota por cuota
        $this->assertSame(159.52, $this->servicio()->plan($this->refri->fresh())['debo']);

        $this->actingAs($this->user)->get(route('contactos.show', $this->aquino))->assertOk()
            ->assertSee('Cuotas de «Refri»')->assertSee('Adelantada')->assertSee('(adelanto)', false);
    }

    public function test_lo_que_sobra_puede_ir_a_las_proximas_cuotas(): void
    {
        $refri = $this->deudaRefri();
        $this->deudas()->registrarPago($this->user, $this->aquino, ['monto' => '17.72', 'fecha' => '2026-11-23', 'destino' => 'ninguno', 'sobrante' => 'proximas']);

        $this->assertSame([CompraCuotasService::PAGADA, CompraCuotasService::PAGADA], [$this->cuota($refri, 19)['estado'], $this->cuota($refri, 20)['estado']]);
        $this->assertSame(8.86, $this->cuota($refri, 20)['pagado']);
        $this->assertSame(0.0, $this->deudas()->vencido($refri->fresh(), Carbon::parse('2026-12-20'))); // la 20 ya se pagó y la 21 vence en enero
    }

    public function test_no_acepta_pagar_mas_de_lo_pendiente(): void
    {
        $refri = $this->deudaRefri();
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '200.00', 'fecha' => '2026-11-23', 'destino' => 'ninguno',
        ])->assertUnprocessable()->assertJsonValidationErrors('resto'); // sobran $83.68: ¿regalo o a su favor?
        $this->assertSame(116.32, $refri->fresh()->pendiente());
    }

    public function test_pantallas_web(): void
    {
        $this->deudaRefri();
        $this->actingAs($this->user)->get(route('compras-cuotas.index'))->assertOk()->assertSee('Refri de Aquino')->assertSee('te la debe')->assertSee('18 de 36 pagadas');
        $this->actingAs($this->user)->get(route('compras-cuotas.show', $this->refri->id))->assertOk()->assertSee('21 de 36')->assertSee('Aquino');
        $this->actingAs($this->user)->get(route('compras-cuotas.plan.edit', $this->refri->id))->assertOk()->assertSee('Cuotas ya pagadas antes');
        $this->actingAs($this->user)->putJson(route('compras-cuotas.plan.update', $this->refri->id), ['cuotas_previas' => 18, 'plazo_original' => 36, 'monto_original' => '320.00'])->assertOk();
        $this->assertSame('320.00', $this->refri->fresh()->monto_original);
        $this->actingAs($this->user)->get(route('contactos.pagos.create', $this->aquino))->assertOk()->assertSee('adelantarlo a las últimas');
        $this->actingAs($this->user)->get(route('tarjetas.show', $this->tarjeta))->assertOk()->assertSee('20 de 36 facturadas');
    }

    public function test_api(): void
    {
        $this->deudaRefri();
        Sanctum::actingAs($this->user);
        $this->getJson('/api/compras-en-cuotas')->assertOk()
            ->assertJsonPath('data.totales.debo', '159.52')->assertJsonPath('data.compras.0.plazo', 36)
            ->assertJsonPath('data.compras.0.proxima.numero', 19)->assertJsonPath('data.compras.0.deuda.contacto', 'Aquino')->assertJsonPath('data.compras.0.cuotas', null);
        $this->getJson("/api/compras-en-cuotas/{$this->refri->id}")->assertOk()->assertJsonCount(18, 'data.cuotas')->assertJsonPath('data.cuotas.0.numero', 19);
        $this->putJson("/api/compras-en-cuotas/{$this->refri->id}/plan", ['cuotas_previas' => 30, 'plazo_original' => 36])->assertUnprocessable();

        $this->postJson("/api/contactos/{$this->aquino->id}/pagos", ['monto' => '8.86', 'fecha' => '2026-11-23', 'destino' => 'ninguno'])->assertCreated()
            ->assertJsonPath('data.vencido', '0.00')->assertJsonPath('data.pendiente', '107.46')
            ->assertJsonPath('data.deudas.0.compra_en_cuotas_id', $this->refri->id)->assertJsonPath('data.deudas.0.cuotas.0.estado', 'pagada')
            ->assertJsonPath('data.deudas.0.cuotas.17.estado', 'adelantada')->assertJsonPath('data.deudas.0.pagos.0.adelanto', true);
    }

    public function test_repartirlo_a_mano_varias_deudas_y_cuotas_en_un_solo_ingreso(): void
    {
        $refri = $this->deudaRefri();
        $camiseta = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Camiseta', 'monto' => '5.00', 'fecha' => '2026-11-20', 'origen' => 'ninguno']);

        // $40: la camiseta, las cuotas 19 y 20 (las próximas) y $17.28 adelantados a las últimas
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '40.00', 'fecha' => '2026-11-25', 'destino' => 'cuenta:'.$this->cuenta->id,
            'reparto' => [
                ['deuda_id' => $camiseta->id, 'monto' => '5.00'],
                ['deuda_id' => $refri->id, 'monto' => '17.72', 'adelanto' => 0],
                ['deuda_id' => $refri->id, 'monto' => '17.28', 'adelanto' => 1],
            ],
        ])->assertOk();

        $this->assertSame(1040.0, app(CuentaService::class)->saldo($this->cuenta)); // un solo ingreso
        $this->assertSame(0.0, $camiseta->fresh()->pendiente());
        $this->assertSame([CompraCuotasService::PAGADA, CompraCuotasService::PAGADA], [$this->cuota($refri, 19)['estado'], $this->cuota($refri, 20)['estado']]);
        // Antes la 32 tenía $7.72: $1.14 la completan y $8.86 + $7.28 van a la 31 y la 30
        $this->assertSame(['adelantada', 'adelantada', 'parcial'], [$this->cuota($refri, 32)['estado'], $this->cuota($refri, 31)['estado'], $this->cuota($refri, 30)['estado']]);
        $this->assertSame(7.28, $this->cuota($refri, 30)['pagado']);
    }

    public function test_no_se_reparte_mas_de_lo_que_se_debe_ni_mas_que_el_pago(): void
    {
        $camiseta = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Camiseta', 'monto' => '5.00', 'fecha' => '2026-11-20', 'origen' => 'ninguno']);
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '10.00', 'fecha' => '2026-11-25', 'destino' => 'ninguno', 'reparto' => [['deuda_id' => $camiseta->id, 'monto' => '6.00']],
        ])->assertUnprocessable()->assertJsonValidationErrors('reparto.0.monto');
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '3.00', 'fecha' => '2026-11-25', 'destino' => 'ninguno', 'reparto' => [['deuda_id' => $camiseta->id, 'monto' => '5.00']],
        ])->assertUnprocessable()->assertJsonValidationErrors('reparto');
        // Sobra dinero sin decir qué hacer con él
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '6.00', 'fecha' => '2026-11-25', 'destino' => 'ninguno',
        ])->assertUnprocessable()->assertJsonValidationErrors('resto');
        $this->assertSame(5.0, $camiseta->fresh()->pendiente());
    }

    public function test_lo_que_sobra_como_regalo_se_queda_en_el_ingreso(): void
    {
        $deuda = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Pizza', 'monto' => '34.99', 'fecha' => '2026-11-20', 'origen' => 'ninguno']);
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '35.00', 'fecha' => '2026-11-25', 'destino' => 'cuenta:'.$this->cuenta->id, 'resto' => 'regalo',
        ])->assertOk()->assertJsonPath('message', 'Pago repartido: Pizza: $ 34.99; de más (regalo): $ 0.01.');

        $this->assertSame([0.0, 1035.0, 0.0], [$deuda->fresh()->pendiente(), app(CuentaService::class)->saldo($this->cuenta), $this->deudas()->aFavor($this->aquino)]);
        $this->assertStringContainsString('incluye $ 0.01 de más', $this->cuenta->movimientos()->latest('id')->value('descripcion'));
    }

    public function test_lo_que_sobra_a_su_favor_se_aplica_a_su_proxima_deuda(): void
    {
        $deuda = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Pizza', 'monto' => '30.00', 'fecha' => '2026-11-20', 'origen' => 'ninguno']);
        $this->actingAs($this->user)->postJson(route('contactos.pagos.store', $this->aquino), [
            'monto' => '40.00', 'fecha' => '2026-11-25', 'destino' => 'efectivo', 'resto' => 'a_favor',
        ])->assertOk();
        $this->assertSame([0.0, 10.0], [$deuda->fresh()->pendiente(), $this->deudas()->aFavor($this->aquino)]);
        $this->actingAs($this->user)->get(route('contactos.show', $this->aquino))->assertOk()->assertSee('a su favor: $ 10.00')->assertSee('A su favor (para lo próximo que deba)');

        $cine = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Cine', 'monto' => '6.00', 'fecha' => '2026-11-26', 'origen' => 'ninguno']);
        $this->assertSame([0.0, 4.0], [$cine->fresh()->pendiente(), $this->deudas()->aFavor($this->aquino)]);
        $bus = $this->deudas()->registrarDeuda($this->user, $this->aquino, ['descripcion' => 'Bus', 'monto' => '9.00', 'fecha' => '2026-11-26', 'origen' => 'ninguno']);
        $this->assertSame([5.0, 0.0], [$bus->fresh()->pendiente(), $this->deudas()->aFavor($this->aquino)]);

        Sanctum::actingAs($this->user);
        $this->getJson("/api/contactos/{$this->aquino->id}")->assertOk()->assertJsonPath('data.a_favor', '0.00')->assertJsonPath('data.pendiente', '5.00');
    }

    public function test_el_formulario_web_ofrece_repartirlo_a_mano(): void
    {
        $this->deudaRefri();
        $this->actingAs($this->user)->get(route('contactos.pagos.create', $this->aquino))->assertOk()
            ->assertSee('Repartirlo yo')->assertSee('Las últimas (adelanto)')->assertSee('Es un regalo o redondeo');
    }
}
