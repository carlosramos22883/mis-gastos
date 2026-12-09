<?php

namespace Tests\Feature;

use App\Models\Cuenta;
use App\Models\TarjetaCredito;
use App\Models\TipoCuenta;
use App\Models\Transferencia;
use App\Models\User;
use App\Services\CuentaService;
use App\Services\TarjetaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Abonar a una tarjeta sin estado de cuenta pendiente: la Cuscatlán tiene poco disponible y se le pagan $14.52 desde la
 * Agrícola. El abono es una transferencia hacia la tarjeta: sale de la cuenta, sube el disponible y baja el próximo corte.
 */
class AbonoTarjetaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private TarjetaCredito $tarjeta;

    private Cuenta $cuenta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hoy('2026-11-10');
        $this->user = User::factory()->create(['email_verified_at' => now(), 'fecha_corte_dia' => 25, 'zona_horaria' => 'America/El_Salvador', 'onboarding_completed' => true]);
        foreach (['tarjetas', 'cuentas', 'efectivo'] as $modulo) {
            foreach (['view', 'create', 'edit', 'delete'] as $accion) {
                $this->user->givePermissionTo(Permission::firstOrCreate(['name' => "{$modulo}.{$accion}", 'guard_name' => 'web']));
            }
        }
        $this->tarjeta = $this->user->tarjetasCredito()->create(['nombre' => 'Cuscatlán', 'limite_credito' => 500, 'dia_corte' => 15, 'dia_pago' => 5, 'fecha_registro' => '2026-10-16', 'color' => '#1D4ED8']);
        $this->servicio()->registrarMovimiento($this->tarjeta, ['tipo' => 'compra', 'descripcion' => 'Super', 'monto' => '490', 'fecha' => '2026-11-01']);
        $this->cuenta = $this->user->cuentas()->create(['nombre' => 'Agrícola', 'tipo_cuenta_id' => TipoCuenta::create(['nombre' => 'Ahorro', 'activo' => true])->id, 'saldo_inicial' => '14.52', 'fecha_inicial' => '2026-10-01']);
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

    private function servicio(): TarjetaService
    {
        return app(TarjetaService::class);
    }

    private function abonar(string $monto, ?string $origen = null)
    {
        return $this->actingAs($this->user)->postJson(route('transferencias.store'), [
            'origen' => $origen ?? 'cuenta:'.$this->cuenta->id, 'destino' => 'tarjeta:'.$this->tarjeta->id,
            'monto' => $monto, 'fecha' => Carbon::now('America/El_Salvador')->toDateString(),
        ]);
    }

    public function test_el_abono_sale_de_la_cuenta_y_sube_el_disponible_sin_estado_de_cuenta(): void
    {
        $this->assertSame(10.0, $this->servicio()->disponible($this->tarjeta));
        $this->assertSame(0, $this->tarjeta->compromisos()->count());

        $this->abonar('14.52')->assertOk()->assertJsonPath('message', 'Transferencia registrada: Agrícola → Tarjeta Cuscatlán.');

        $this->assertSame(24.52, $this->servicio()->disponible($this->tarjeta));
        $this->assertSame(0.0, app(CuentaService::class)->saldo($this->cuenta));
        $credito = $this->tarjeta->movimientos()->where('tipo', 'credito')->sole();
        $this->assertSame('Abono desde Agrícola', $credito->descripcion);
        $this->assertFalse($this->servicio()->esEditable($credito)); // se gestiona desde su transferencia

        $pago = $this->servicio()->pagos($this->tarjeta)->sole();
        $this->assertSame(['cuenta', 'Agrícola', 14.52], [$pago['clase'], $pago['desde'], $pago['monto']]);
    }

    public function test_el_abono_baja_el_proximo_corte(): void
    {
        $this->abonar('14.52')->assertOk();

        $this->hoy('2026-11-20');
        $this->servicio()->generarEstados($this->tarjeta);

        $estado = $this->tarjeta->estadosCuenta()->sole();
        $this->assertSame('475.48', $estado->total);
        $this->assertSame('475.48', $estado->compromiso->monto);
    }

    public function test_eliminar_el_abono_antes_del_corte_lo_revierte_y_despues_no_se_puede(): void
    {
        $this->abonar('10')->assertOk();
        $transferencia = Transferencia::sole();

        $this->actingAs($this->user)->deleteJson(route('transferencias.destroy', $transferencia))->assertOk();
        $this->assertSame(10.0, $this->servicio()->disponible($this->tarjeta));
        $this->assertSame(14.52, app(CuentaService::class)->saldo($this->cuenta));
        $this->assertSame(0, $this->tarjeta->movimientos()->where('tipo', 'credito')->count());

        $this->hoy('2026-11-14');
        $this->abonar('10')->assertOk();
        $this->hoy('2026-11-20');
        $this->servicio()->generarEstados($this->tarjeta);
        $this->actingAs($this->user)->deleteJson(route('transferencias.destroy', Transferencia::sole()))
            ->assertStatus(422)->assertJsonValidationErrors(['monto' => 'el abono ya se aplicó']);
    }

    public function test_no_se_abona_mas_de_lo_que_tiene_la_cuenta(): void
    {
        $this->abonar('20')->assertStatus(422)->assertJsonValidationErrors('monto');
        $this->assertSame(0, Transferencia::count());
    }

    public function test_no_se_abona_una_tarjeta_con_otra_tarjeta(): void
    {
        $otra = $this->user->tarjetasCredito()->create(['nombre' => 'Agrícola Visa', 'limite_credito' => 1000, 'dia_corte' => 20, 'dia_pago' => 10, 'fecha_registro' => '2026-10-21', 'permite_avances' => true]);

        $this->abonar('5', 'tarjeta:'.$otra->id)->assertStatus(422)->assertJsonValidationErrors('destino');
    }

    public function test_sin_permiso_de_tarjetas_no_se_abona_ni_se_ofrece(): void
    {
        $this->user->revokePermissionTo('tarjetas.create');

        $this->abonar('5')->assertForbidden();
        $this->actingAs($this->user)->get(route('transferencias.create'))->assertOk()->assertDontSee('(abono)');
    }

    public function test_el_formulario_y_la_tarjeta_ofrecen_abonar(): void
    {
        $this->actingAs($this->user)->get(route('transferencias.create', ['destino' => 'tarjeta:'.$this->tarjeta->id]))
            ->assertOk()->assertSee('Tarjeta Cuscatlán (abono)');
        $this->actingAs($this->user)->get(route('tarjetas.show', $this->tarjeta))->assertOk()->assertSee('Abonar');
    }

    public function test_api_ofrece_la_tarjeta_como_destino_y_registra_el_abono(): void
    {
        Sanctum::actingAs($this->user);

        $destinos = collect($this->getJson('/api/transferencias/opciones')->assertOk()->json('data.destinos'));
        $this->assertSame('10.00', $destinos->firstWhere('valor', 'tarjeta:'.$this->tarjeta->id)['saldo']);

        $this->postJson('/api/transferencias', [
            'origen' => 'cuenta:'.$this->cuenta->id, 'destino' => 'tarjeta:'.$this->tarjeta->id, 'monto' => '14.52', 'fecha' => '2026-11-10',
        ])->assertCreated()->assertJsonPath('data.destino', 'Tarjeta Cuscatlán');
        $this->assertSame(24.52, $this->servicio()->disponible($this->tarjeta));
    }
}
