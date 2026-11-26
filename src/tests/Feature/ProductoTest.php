<?php

namespace Tests\Feature;

use App\Models\Articulo;
use App\Models\Catalogos\CategoriaDespensa;
use App\Models\Producto;
use App\Models\User;
use App\Services\HogarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Artículos de la despensa («Cereal») y sus opciones aceptadas (productos), en la web. */
class ProductoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $enlatados;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->usuario();
        $this->enlatados = CategoriaDespensa::where('nombre', 'Enlatados')->value('id');
    }

    private function usuario(array $permisos = ['view', 'create', 'edit', 'delete']): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed' => true]);
        foreach ($permisos as $accion) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => "despensa.{$accion}", 'guard_name' => 'web']));
        }

        return $user;
    }

    private function datosArticulo(array $cambios = []): array
    {
        return $cambios + ['nombre' => 'Sardina', 'categoria_despensa_id' => $this->enlatados, 'importancia' => 'basico', 'duracion' => 'duradero',
            'cantidad_ideal' => '4', 'avisar_cuando' => '1', 'margen' => '', 'notas' => ''];
    }

    private function crearArticulo(array $cambios = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user)->post(route('articulos.store'), $this->datosArticulo($cambios), ['Accept' => 'application/json']);
    }

    private function articulo(array $cambios = [], ?User $user = null): Articulo
    {
        $this->crearArticulo($cambios, $user)->assertOk();

        return Articulo::latest('id')->first();
    }

    private function datos(Articulo $articulo, array $cambios = []): array
    {
        return $cambios + ['articulo_id' => $articulo->id, 'nombre' => 'Atún en trocitos', 'marca' => 'Sardimar', 'cantidad' => '140', 'unidad' => 'g',
            'codigo_barras' => '7441002637789', 'notas' => 'En aceite'];
    }

    private function crear(Articulo $articulo, array $cambios = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user)->post(route('productos.store'), $this->datos($articulo, $cambios), ['Accept' => 'application/json']);
    }

    public function test_registrar_un_articulo_y_sus_opciones_con_foto(): void
    {
        Storage::fake('local');
        $this->crearArticulo()->assertOk()->assertJsonPath('articulo_id', Articulo::sole()->id);
        $sardina = Articulo::sole();
        $this->assertSame(4, $sardina->cantidad_ideal);
        $this->assertSame($this->user->hogar_id, $sardina->hogar_id);

        $this->crear($sardina, ['foto' => UploadedFile::fake()->image('atun.jpg', 800, 800)])
            ->assertOk()->assertJson(['success' => true, 'message' => 'Opción agregada a Sardina: Atún en trocitos · Sardimar · 140 g.']);
        $this->crear($sardina, ['nombre' => 'Con chile', 'marca' => 'Pacífico Azul', 'codigo_barras' => ''])->assertOk();

        [$atun, $conChile] = $sardina->opciones()->get()->all();
        $this->assertSame([0, 1], [$atun->orden, $conChile->orden], 'la nueva queda al final');
        $this->assertSame('140 g', $atun->presentacion());
        Storage::disk('local')->assertExists($atun->foto);
        $this->assertStringStartsWith("productos/{$this->user->hogar_id}/", $atun->foto);

        $this->actingAs($this->user)->get(route('articulos.index'))->assertOk()
            ->assertSee('Sardina')->assertSee('2 opciones · tu favorita primero')->assertSee('Atún en trocitos · Sardimar · 140 g')
            ->assertSee('Con chile · Pacífico Azul')->assertSee('Básico')->assertSee('Enlatados')->assertSee('Sin precios');
        $this->actingAs($this->user)->get($atun->urlFoto())->assertOk();
    }

    public function test_presentacion_nombre_y_medida(): void
    {
        $papel = new Articulo(['nombre' => 'Papel higiénico']);
        $p = (new Producto(['marca' => 'Scott', 'cantidad' => 40, 'unidad' => 'unidad']))->setRelation('articulo', $papel);
        $this->assertSame('Papel higiénico Scott 40 unidades', $p->nombreCompleto(), 'sin nombre se llama como su artículo');
        $this->assertSame('Scott · 40 unidades', $p->nombreOpcion());
        $this->assertSame([40.0, 'unidades'], $p->medida());

        $p->fill(['nombre' => 'Leche', 'marca' => null, 'cantidad' => 1, 'unidad' => 'l']);
        $this->assertSame('1 L', $p->presentacion());
        $this->assertSame([1000.0, 'volumen'], $p->medida());
        $p->fill(['cantidad' => 1, 'unidad' => 'unidad']);
        $this->assertSame('1 unidad', $p->presentacion());
        $p->fill(['cantidad' => 0.5, 'unidad' => 'kg']);
        $this->assertSame('0.5 kg', $p->presentacion());
        $this->assertSame([500.0, 'masa'], $p->medida());
        $p->fill(['cantidad' => null, 'unidad' => null]);
        $this->assertSame('', $p->presentacion());
        $this->assertNull($p->medida());
        $this->assertSame('Leche', $p->nombreCompleto());
    }

    public function test_la_coma_decimal_y_los_espacios_del_codigo_se_aceptan(): void
    {
        $this->crear($this->articulo(), ['cantidad' => '1,5', 'unidad' => 'l', 'codigo_barras' => '7441 0026 3778 9'])->assertOk();

        $producto = Producto::sole();
        $this->assertSame('1.5 L', $producto->presentacion());
        $this->assertSame('7441002637789', $producto->codigo_barras);
    }

    public function test_validaciones(): void
    {
        $this->crearArticulo(['nombre' => '', 'importancia' => 'urgente', 'margen' => '150'])
            ->assertStatus(422)->assertJsonValidationErrors(['nombre', 'importancia', 'margen']);
        $this->crearArticulo(['cantidad_ideal' => '2', 'avisar_cuando' => '2'])
            ->assertStatus(422)->assertJsonValidationErrors(['avisar_cuando' => 'menor que la cantidad ideal']);
        $sardina = $this->articulo(['cantidad_ideal' => '', 'avisar_cuando' => '', 'margen' => '10 %']);
        $this->assertSame(10, $sardina->margen);

        $this->crear($sardina, ['codigo_barras' => '12AB', 'cantidad' => '140', 'unidad' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['codigo_barras', 'unidad']);
        $this->crear($sardina, ['articulo_id' => ''])->assertStatus(422)->assertJsonValidationErrors('articulo_id');
        $this->crear($sardina, ['nombre' => '', 'cantidad' => '', 'unidad' => '', 'marca' => '', 'codigo_barras' => ''])
            ->assertOk(); // una opción puede ser solo el artículo
    }

    public function test_no_se_repite_el_articulo_la_opcion_ni_el_codigo_de_barras(): void
    {
        $sardina = $this->articulo();
        $this->crearArticulo(['nombre' => ' SARDINA'])->assertStatus(422)->assertJsonValidationErrors(['nombre' => 'Agrégale ahí otra opción']);
        $this->crear($sardina)->assertOk();

        $this->crear($sardina, ['nombre' => 'ATÚN EN TROCITOS ', 'marca' => 'sardimar', 'codigo_barras' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['nombre' => 'misma marca y presentación']);
        $this->crear($sardina, ['nombre' => 'Otro atún'])
            ->assertStatus(422)->assertJsonValidationErrors(['codigo_barras' => 'Ya tienes una opción con ese código']);
        // Otra presentación de la misma sí se puede (la Coca-Cola de 3 L y la de 2.5 L)
        $this->crear($sardina, ['cantidad' => '420', 'codigo_barras' => ''])->assertOk();
        // La misma opción en otro artículo, y otro hogar con lo mismo
        $this->crear($this->articulo(['nombre' => 'Atún']), ['codigo_barras' => ''])->assertOk();
        $otro = $this->usuario();
        $this->crear($this->articulo([], $otro), [], $otro)->assertOk();
        $this->assertSame(4, Producto::count());
    }

    public function test_ordenar_las_opciones_la_favorita_primero(): void
    {
        $cereal = $this->articulo(['nombre' => 'Cereal']);
        foreach (['Corn Flakes', 'Zucaritas', 'Choco Krispis'] as $nombre) {
            $this->crear($cereal, ['nombre' => $nombre, 'marca' => '', 'codigo_barras' => ''])->assertOk();
        }
        [$corn, $zuca, $choco] = $cereal->opciones()->pluck('id')->all();

        $this->actingAs($this->user)->putJson(route('articulos.orden', $cereal), ['productos' => [$zuca, $choco, $corn]])->assertOk();
        $this->assertSame(['Zucaritas', 'Choco Krispis', 'Corn Flakes'], $cereal->opciones()->pluck('nombre')->all());

        $this->actingAs($this->user)->putJson(route('articulos.orden', $cereal), ['productos' => [$zuca, $choco]])
            ->assertStatus(422)->assertJsonValidationErrors('productos');
        $this->actingAs($this->user)->putJson(route('articulos.orden', $cereal), ['productos' => [$zuca, $zuca, $corn]])
            ->assertStatus(422)->assertJsonValidationErrors('productos');

        // Pasarla a otro artículo la deja al final de ese
        $otro = $this->articulo(['nombre' => 'Avena']);
        $this->crear($otro, ['nombre' => 'Quaker', 'marca' => '', 'codigo_barras' => '']);
        $this->actingAs($this->user)->put(route('productos.update', $zuca), ['articulo_id' => $otro->id, 'nombre' => 'Zucaritas'], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['Quaker', 'Zucaritas'], $otro->opciones()->pluck('nombre')->all());
    }

    public function test_editar_quitar_la_foto_y_archivar(): void
    {
        Storage::fake('local');
        $sardina = $this->articulo();
        $this->crear($sardina, ['foto' => UploadedFile::fake()->image('atun.jpg')])->assertOk();
        $producto = Producto::sole();
        $foto = $producto->foto;

        $this->actingAs($this->user)->put(route('productos.update', $producto), $this->datos($sardina, ['quitar_foto' => '1', 'marca' => 'Calvo']), ['Accept' => 'application/json'])
            ->assertOk();
        $producto->refresh();
        $this->assertNull($producto->foto);
        $this->assertSame('Calvo', $producto->marca);
        Storage::disk('local')->assertMissing($foto);

        $this->actingAs($this->user)->put(route('articulos.update', $sardina), $this->datosArticulo(['activo' => '0', 'importancia' => 'ocasional']), ['Accept' => 'application/json'])
            ->assertOk();
        $sardina->refresh();
        $this->assertFalse($sardina->activo);
        $this->assertSame('ocasional', $sardina->importancia);
        $this->actingAs($this->user)->get(route('articulos.index'))->assertOk()->assertDontSee('Sardina');
        $this->actingAs($this->user)->get(route('articulos.index', ['archivados' => 1]))->assertOk()->assertSee('Sardina');
    }

    public function test_quitar_una_opcion_borra_la_foto_y_eliminar_el_articulo(): void
    {
        Storage::fake('local');
        $sardina = $this->articulo();
        $this->crear($sardina, ['foto' => UploadedFile::fake()->image('atun.jpg')])->assertOk();
        $producto = Producto::sole();

        $this->actingAs($this->user)->deleteJson(route('productos.destroy', $producto))->assertOk();
        $this->assertSame(0, Producto::count());
        Storage::disk('local')->assertMissing($producto->foto);

        // Sin historial se borra con sus opciones; con precios se archiva
        $this->crear($sardina)->assertOk();
        $this->actingAs($this->user)->deleteJson(route('articulos.destroy', $sardina))->assertOk()->assertJsonPath('message', 'Eliminado: Sardina.');
        $this->assertSame(0, Articulo::count() + Producto::count());

        $atun = $this->articulo(['nombre' => 'Atún']);
        $this->crear($atun)->assertOk();
        $tienda = $this->user->tiendas()->create(['nombre' => 'Walmart', 'activo' => true]);
        $this->actingAs($this->user)->postJson(route('productos.precios.store', Producto::sole()), ['tienda_id' => $tienda->id, 'precio' => '1.25'])->assertOk();
        $this->actingAs($this->user)->deleteJson(route('articulos.destroy', $atun))->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'Ya no los compro'));
        $this->assertFalse($atun->fresh()->activo);
        $this->assertSame(1, Producto::count());
    }

    public function test_lista_basicos_primero_y_filtros(): void
    {
        $lacteos = CategoriaDespensa::where('nombre', 'Lácteos y huevos')->value('id');
        $this->crear($this->articulo(['nombre' => 'Sardina', 'importancia' => 'ocasional']), ['nombre' => '', 'marca' => 'Calvo', 'codigo_barras' => ''])->assertOk();
        $this->crear($this->articulo(['nombre' => 'Leche', 'categoria_despensa_id' => $lacteos, 'duracion' => 'perecedero']), ['nombre' => '', 'marca' => 'Salud', 'cantidad' => '1', 'unidad' => 'l', 'codigo_barras' => ''])->assertOk();
        $this->crear($this->articulo(['nombre' => 'Atún']))->assertOk();

        $html = $this->actingAs($this->user)->get(route('articulos.index'))->assertOk()->assertSee('3 en la despensa · 2 básicos')->assertSee('Anotar vencimiento')->getContent();
        $this->assertLessThan(strpos($html, 'Sardina'), strpos($html, 'Leche'));
        $this->assertLessThan(strpos($html, 'Sardina'), strpos($html, 'Atún'));

        $this->actingAs($this->user)->get(route('articulos.index', ['buscar' => 'salud']))->assertSee('Leche')->assertDontSee('Sardina');
        $this->actingAs($this->user)->get(route('articulos.index', ['buscar' => 'trocitos']))->assertSee('Atún')->assertDontSee('Leche');
        $this->actingAs($this->user)->get(route('articulos.index', ['buscar' => '7441002637789']))->assertSee('Atún')->assertDontSee('Leche');
        $this->actingAs($this->user)->get(route('articulos.index', ['categoria' => $lacteos]))->assertSee('Leche')->assertDontSee('Atún');
        $this->actingAs($this->user)->get(route('articulos.index', ['importancia' => 'ocasional']))->assertSee('Sardina')->assertDontSee('Leche');
        $this->actingAs($this->user)->get(route('productos.index'))->assertRedirect(route('articulos.index'));
    }

    public function test_otro_hogar_no_ve_ni_toca_el_articulo_la_opcion_ni_su_foto(): void
    {
        Storage::fake('local');
        $sardina = $this->articulo();
        $this->crear($sardina, ['foto' => UploadedFile::fake()->image('atun.jpg')])->assertOk();
        $producto = Producto::sole();
        $otro = $this->usuario();

        $this->actingAs($otro)->get(route('articulos.index'))->assertOk()->assertDontSee('Sardina');
        $this->actingAs($otro)->get(route('articulos.edit', $sardina))->assertNotFound();
        $this->actingAs($otro)->get(route('productos.edit', $producto))->assertNotFound();
        $this->actingAs($otro)->get(route('productos.create', ['articulo' => $sardina->id]))->assertNotFound();
        $this->actingAs($otro)->get($producto->urlFoto())->assertNotFound();
        $this->actingAs($otro)->putJson(route('productos.update', $producto), $this->datos($sardina))->assertNotFound();
        $this->actingAs($otro)->putJson(route('articulos.update', $sardina), $this->datosArticulo())->assertNotFound();
        $this->actingAs($otro)->putJson(route('articulos.orden', $sardina), ['productos' => [$producto->id]])->assertNotFound();
        $this->actingAs($otro)->deleteJson(route('productos.destroy', $producto))->assertNotFound();
        $this->actingAs($otro)->deleteJson(route('articulos.destroy', $sardina))->assertNotFound();
        // Ni agregarle opciones a un artículo ajeno
        $this->crear($sardina, ['codigo_barras' => ''], $otro)->assertStatus(422)->assertJsonValidationErrors('articulo_id');
        $this->assertSame(1, Producto::count());
    }

    public function test_los_miembros_del_hogar_comparten_la_despensa(): void
    {
        $this->crear($this->articulo())->assertOk();
        $pareja = $this->usuario();
        Notification::fake();
        $invitacion = app(HogarService::class)->invitar($this->user, $pareja->email);
        app(HogarService::class)->aceptar($pareja, $invitacion);

        $this->actingAs($pareja->fresh())->get(route('articulos.index'))->assertOk()->assertSee('Sardina')->assertSee('Atún en trocitos');
    }

    public function test_cada_accion_exige_su_permiso(): void
    {
        $soloVer = $this->usuario(['view']);
        $sinPermiso = $this->usuario([]);
        $sardina = $this->articulo();

        $this->actingAs($sinPermiso)->get(route('articulos.index'))->assertForbidden();
        $this->actingAs($soloVer)->get(route('articulos.index'))->assertOk()->assertDontSee('Agregar a la despensa');
        $this->actingAs($soloVer)->post(route('articulos.store'), $this->datosArticulo(['nombre' => 'Atún']), ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($soloVer)->post(route('productos.store'), $this->datos($sardina), ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($soloVer)->putJson(route('articulos.orden', $sardina), ['productos' => []])->assertForbidden();
        $this->actingAs($this->user)->get(route('articulos.index'))->assertSee('Agregar a la despensa')->assertSee('+ Agregar opción');
        $this->actingAs($this->user)->get(route('articulos.create'))->assertOk()->assertSee('Agregar a la despensa')->assertSee('Enlatados');
        $this->actingAs($this->user)->get(route('productos.create', ['articulo' => $sardina->id]))->assertOk()->assertSee('Nueva opción')->assertSee('De Sardina');
    }

    public function test_la_categoria_es_un_catalogo_del_administrador_y_no_se_elimina_si_esta_en_uso(): void
    {
        $this->articulo();
        $admin = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed' => true]);
        foreach (['view', 'delete'] as $accion) {
            $admin->givePermissionTo(Permission::firstOrCreate(['name' => "categorias_despensa.{$accion}", 'guard_name' => 'web']));
        }

        $this->actingAs($admin)->get(route('admin.catalogos.categorias-despensa.index'))->assertOk();
        $this->actingAs($admin)->deleteJson(route('admin.catalogos.categorias-despensa.destroy', $this->enlatados))->assertJsonValidationErrors('catalogo');
        $this->assertTrue(CategoriaDespensa::whereKey($this->enlatados)->exists());
    }
}
