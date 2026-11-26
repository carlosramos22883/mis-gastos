<?php

use App\Http\Controllers\Admin\BancoController;
use App\Http\Controllers\Admin\CatalogoGenericoController;
use App\Http\Controllers\Admin\MarcaRedController;
use App\Http\Controllers\Admin\MonedaController;
use App\Http\Controllers\Admin\RoleManagementController;
use App\Http\Controllers\Admin\TipoCuentaController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\ArticuloController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\CargoFijoController;
use App\Http\Controllers\CategoriaPersonalController;
use App\Http\Controllers\CompraCuotasController;
use App\Http\Controllers\CompraPagoController;
use App\Http\Controllers\CompromisoController;
use App\Http\Controllers\ContactoController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EstadoCuentaController;
use App\Http\Controllers\EventoController;
use App\Http\Controllers\HogarController;
use App\Http\Controllers\IngresoController;
use App\Http\Controllers\IrAMovimientoController;
use App\Http\Controllers\ListaCompraController;
use App\Http\Controllers\MovimientoCuentaController;
use App\Http\Controllers\MovimientoEfectivoController;
use App\Http\Controllers\MovimientoTarjetaController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PagoCompromisoController;
use App\Http\Controllers\PreciosEnLineaController;
use App\Http\Controllers\PrestamoController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProyeccionController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\SocialAuthController;
use App\Http\Controllers\TarjetaCreditoController;
use App\Http\Controllers\TiendaController;
use App\Http\Controllers\TransferenciaController;
use App\Http\Requests\ReporteRequest;
use App\Services\DashboardService;
use App\Support\CatalogosAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('login');
});

Route::get('/dashboard', DashboardController::class)->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware(['throttle:6,1'])->get('/verify-email/{id}/{hash}', VerifyEmailController::class)
    ->name('verification.verify');

Route::middleware('auth')->group(function () {
    Route::get('/onboarding', [OnboardingController::class, 'create'])->name('onboarding.create');
    Route::post('/onboarding/progress', [OnboardingController::class, 'progress'])->name('onboarding.progress');
    Route::get('/onboarding/progress', [OnboardingController::class, 'progress'])->name('onboarding.progress.data');
    Route::post('/onboarding', [OnboardingController::class, 'store'])->name('onboarding.store');
    Route::resource('compromisos', CompromisoController::class)->except([])
        ->middlewareFor(['index', 'show'], 'can:compromisos.view')
        ->middlewareFor(['create', 'store'], 'can:compromisos.create')
        ->middlewareFor(['edit', 'update'], 'can:compromisos.edit')
        ->middlewareFor('destroy', 'can:compromisos.delete');
    // La regla de la serie a la que pertenece un pago (se aplica a los pagos futuros sin tocar)
    Route::post('compromisos/{compromiso}/cubrir', [CompromisoController::class, 'cubrir'])
        ->middleware('can:compromisos.edit')->name('compromisos.cubrir');
    Route::post('compromisos/{compromiso}/repartir', [CompromisoController::class, 'repartir'])
        ->middleware('can:compromisos.edit')->name('compromisos.repartir');
    Route::delete('presupuesto-traspasos/{traspaso}', [CompromisoController::class, 'deshacerTraspaso'])
        ->middleware('can:compromisos.edit')->name('presupuesto-traspasos.destroy');
    Route::get('compromisos/{compromiso}/serie/edit', [CompromisoController::class, 'editSerie'])
        ->middleware('can:compromisos.edit')->name('compromisos.serie.edit');
    Route::put('compromisos/{compromiso}/serie', [CompromisoController::class, 'updateSerie'])
        ->middleware('can:compromisos.edit')->name('compromisos.serie.update');
    Route::get('compromisos/{compromiso}/pagar', [PagoCompromisoController::class, 'create'])
        ->middleware('can:compromisos.view')->name('compromisos.pagar');
    Route::post('compromisos/{compromiso}/pagar', [PagoCompromisoController::class, 'store'])
        ->middleware('can:compromisos.view')->name('compromisos.pagar.store');

    // Cuentas bancarias y billeteras
    Route::resource('cuentas', CuentaController::class)
        ->middlewareFor(['index', 'show'], 'can:cuentas.view')
        ->middlewareFor(['create', 'store'], 'can:cuentas.create')
        ->middlewareFor(['edit', 'update'], 'can:cuentas.edit')
        ->middlewareFor('destroy', 'can:cuentas.delete');
    Route::get('cuentas/{cuenta}/export', [CuentaController::class, 'export'])
        ->middleware('can:cuentas.export')->name('cuentas.export');
    Route::prefix('cuentas/{cuenta}/movimientos')->name('cuentas.movimientos.')->controller(MovimientoCuentaController::class)->group(function () {
        Route::get('create', 'create')->middleware('can:cuentas.create')->name('create');
        Route::post('/', 'store')->middleware('can:cuentas.create')->name('store');
        Route::get('{movimiento}/edit', 'edit')->middleware('can:cuentas.edit')->name('edit');
        Route::put('{movimiento}', 'update')->middleware('can:cuentas.edit')->name('update');
        Route::delete('{movimiento}', 'destroy')->middleware('can:cuentas.delete')->name('destroy');
    });

    // Transferencias entre efectivo y cuentas (y avances de tarjeta)
    Route::get('transferencias/create', [TransferenciaController::class, 'create'])
        ->middleware('can:cuentas.create')->name('transferencias.create');
    Route::post('transferencias', [TransferenciaController::class, 'store'])
        ->middleware('can:cuentas.create')->name('transferencias.store');
    Route::delete('transferencias/{transferencia}', [TransferenciaController::class, 'destroy'])
        ->middleware('can:cuentas.delete')->name('transferencias.destroy');

    Route::get('compromisos-export', [CompromisoController::class, 'export'])
        ->middleware('can:compromisos.export')->name('compromisos.export');
    Route::resource('tarjetas', TarjetaCreditoController::class)
        ->middlewareFor(['index', 'show'], 'can:tarjetas.view')
        ->middlewareFor(['create', 'store'], 'can:tarjetas.create')
        ->middlewareFor(['edit', 'update'], 'can:tarjetas.edit')
        ->middlewareFor('destroy', 'can:tarjetas.delete');
    // Compras de tarjeta en cuotas: total, pagado, lo que se debe y sus cuotas
    Route::prefix('compras-en-cuotas')->name('compras-cuotas.')->controller(CompraCuotasController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:tarjetas.view')->name('index');
        Route::get('{movimiento}', 'show')->whereNumber('movimiento')->middleware('can:tarjetas.view')->name('show');
        Route::get('{movimiento}/plan', 'editarPlan')->whereNumber('movimiento')->middleware('can:tarjetas.edit')->name('plan.edit');
        Route::put('{movimiento}/plan', 'guardarPlan')->whereNumber('movimiento')->middleware('can:tarjetas.edit')->name('plan.update');
    });
    Route::get('tarjetas-export', [TarjetaCreditoController::class, 'export'])
        ->middleware('can:tarjetas.export')->name('tarjetas.export');
    Route::prefix('tarjetas/{tarjeta}/movimientos')->name('tarjetas.movimientos.')->controller(MovimientoTarjetaController::class)->group(function () {
        Route::get('create', 'create')->middleware('can:tarjetas.create')->name('create');
        Route::post('/', 'store')->middleware('can:tarjetas.create')->name('store');
        Route::get('{movimiento}/edit', 'edit')->middleware('can:tarjetas.edit')->name('edit');
        Route::put('{movimiento}', 'update')->middleware('can:tarjetas.edit')->name('update');
        Route::delete('{movimiento}', 'destroy')->middleware('can:tarjetas.delete')->name('destroy');
    });
    // Cargos fijos de una tarjeta (seguro, membresía…): se agregan solos en cada corte
    Route::prefix('tarjetas/{tarjeta}/cargos-fijos')->name('tarjetas.cargos.')->controller(CargoFijoController::class)->group(function () {
        Route::get('create', 'create')->middleware('can:tarjetas.edit')->name('create');
        Route::post('/', 'store')->middleware('can:tarjetas.edit')->name('store');
        Route::get('{cargo}/edit', 'edit')->middleware('can:tarjetas.edit')->name('edit');
        Route::put('{cargo}', 'update')->middleware('can:tarjetas.edit')->name('update');
        Route::delete('{cargo}', 'destroy')->middleware('can:tarjetas.edit')->name('destroy');
    });
    Route::prefix('estados-cuenta/{estado}')->name('estados-cuenta.')->controller(EstadoCuentaController::class)->group(function () {
        Route::get('/', 'show')->middleware('can:tarjetas.view')->name('show');
        Route::patch('fecha-limite', 'fechaLimite')->middleware('can:tarjetas.edit')->name('fecha-limite');
        Route::patch('intereses', 'intereses')->middleware('can:tarjetas.edit')->name('intereses');
        Route::get('mora', 'moraForm')->middleware('can:tarjetas.create')->name('mora.create');
        Route::post('mora', 'mora')->middleware('can:tarjetas.create')->name('mora.store');
    });
    // Despensa: artículos que el hogar compra («Cereal») y sus opciones aceptadas (productos: marca y presentación)
    Route::resource('articulos', ArticuloController::class)->except('show')
        ->middlewareFor('index', 'can:despensa.view')
        ->middlewareFor(['create', 'store'], 'can:despensa.create')
        ->middlewareFor(['edit', 'update'], 'can:despensa.edit')
        ->middlewareFor('destroy', 'can:despensa.delete');
    Route::patch('articulos/{articulo}/despensa', [ArticuloController::class, 'despensa'])->middleware('can:despensa.edit')->name('articulos.despensa');
    Route::put('articulos/{articulo}/orden', [ArticuloController::class, 'ordenar'])->middleware('can:despensa.edit')->name('articulos.orden');
    Route::resource('productos', ProductoController::class)->except('show')
        ->middlewareFor('index', 'can:despensa.view')
        ->middlewareFor(['create', 'store'], 'can:despensa.create')
        ->middlewareFor(['edit', 'update'], 'can:despensa.edit')
        ->middlewareFor('destroy', 'can:despensa.delete');
    Route::get('productos/{producto}/foto', [ProductoController::class, 'foto'])->middleware('can:despensa.view')->name('productos.foto');
    Route::get('productos/{producto}/precios', [ProductoController::class, 'precios'])->middleware('can:despensa.view')->name('productos.precios');
    Route::post('productos/{producto}/precios', [ProductoController::class, 'anotarPrecio'])->middleware('can:despensa.edit')->name('productos.precios.store');
    Route::delete('productos/{producto}/precios/{precio}', [ProductoController::class, 'eliminarPrecio'])->middleware('can:despensa.edit')->name('productos.precios.destroy');
    Route::controller(PreciosEnLineaController::class)->group(function () {
        Route::get('productos/{producto}/en-linea/{fuente}', 'buscar')->whereIn('fuente', ['walmart', 'donjuan', 'selectos'])->middleware('can:despensa.edit')->name('productos.en-linea.buscar');
        Route::post('productos/{producto}/en-linea/{fuente}', 'enlazar')->whereIn('fuente', ['walmart', 'donjuan', 'selectos'])->middleware('can:despensa.edit')->name('productos.en-linea.store');
        Route::delete('productos/{producto}/en-linea/{fuente}', 'desenlazar')->whereIn('fuente', ['walmart', 'donjuan', 'selectos'])->middleware('can:despensa.edit')->name('productos.en-linea.destroy');
        Route::post('compras/{lista}/consultas', 'iniciar')->middleware('can:despensa.edit')->name('compras.consultas.store');
        Route::post('compras/{lista}/consultas/{consulta}/siguiente', 'siguiente')->middleware('can:despensa.edit')->name('compras.consultas.siguiente');
    });
    // Tiendas donde compra el hogar
    Route::resource('tiendas', TiendaController::class)->except('show')
        ->middlewareFor('index', 'can:despensa.view')
        ->middlewareFor(['create', 'store'], 'can:despensa.create')
        ->middlewareFor(['edit', 'update'], 'can:despensa.edit')
        ->middlewareFor('destroy', 'can:despensa.delete');
    Route::post('tiendas/comunes', [TiendaController::class, 'comunes'])->middleware('can:despensa.create')->name('tiendas.comunes');
    // Listas de compras (una abierta por hogar) e historial
    Route::controller(ListaCompraController::class)->prefix('compras')->name('compras.')->group(function () {
        Route::get('/', 'index')->middleware('can:despensa.view')->name('index');
        Route::post('/', 'store')->middleware('can:despensa.create')->name('store');
        Route::get('{lista}', 'show')->middleware('can:despensa.view')->name('show');
        Route::get('{lista}/ruta', 'ruta')->middleware('can:despensa.view')->name('ruta');
        Route::delete('{lista}', 'destroy')->middleware('can:despensa.delete')->name('destroy');
        Route::post('{lista}/faltantes', 'agregarFaltantes')->middleware('can:despensa.edit')->name('faltantes');
        Route::post('{lista}/terminar', 'terminar')->middleware('can:despensa.edit')->name('terminar');
        Route::patch('{lista}/tienda', 'elegirTienda')->middleware('can:despensa.edit')->name('tienda');
        Route::post('{lista}/items', 'agregarItem')->middleware('can:despensa.edit')->name('items.store');
        Route::patch('{lista}/items/{item}', 'actualizarItem')->middleware('can:despensa.edit')->name('items.update');
        Route::delete('{lista}/items/{item}', 'quitarItem')->middleware('can:despensa.edit')->name('items.destroy');
    });
    Route::controller(CompraPagoController::class)->prefix('compras/{lista}')->name('compras.')->group(function () {
        Route::get('pagar', 'create')->middleware('can:despensa.edit')->name('pagar');
        Route::post('pagar', 'store')->middleware('can:despensa.edit')->name('pagar.store');
        Route::delete('pagos/{pago}', 'destroy')->middleware('can:despensa.edit')->name('pagos.destroy');
    });
    // Contactos (personas, tiendas, empresas…) y lo que nos deben
    Route::resource('contactos', ContactoController::class)
        ->middlewareFor(['index', 'show'], 'can:contactos.view')
        ->middlewareFor(['create', 'store'], 'can:contactos.create')
        ->middlewareFor(['edit', 'update'], 'can:contactos.edit')
        ->middlewareFor('destroy', 'can:contactos.delete');
    Route::controller(ContactoController::class)->group(function () {
        Route::get('contactos/{contacto}/foto', 'foto')->middleware('can:contactos.view')->name('contactos.foto');
        Route::get('nos-deben', 'nosDeben')->middleware('can:deudores.view')->name('deudores.index');
        Route::get('contactos/{contacto}/deudas/create', 'crearDeuda')->middleware('can:deudores.create')->name('contactos.deudas.create');
        Route::post('contactos/{contacto}/deudas', 'guardarDeuda')->middleware('can:deudores.create')->name('contactos.deudas.store');
        Route::get('movimientos/{clase}/{id}/deuda', 'crearVinculo')->whereIn('clase', ['efectivo', 'cuenta', 'tarjeta'])->whereNumber('id')->middleware('can:deudores.create')->name('movimientos.deuda.create');
        Route::post('movimientos/{clase}/{id}/deuda', 'guardarVinculo')->whereIn('clase', ['efectivo', 'cuenta', 'tarjeta'])->whereNumber('id')->middleware('can:deudores.create')->name('movimientos.deuda.store');
        Route::delete('deudas/{deuda}', 'eliminarDeuda')->middleware('can:deudores.delete')->name('deudas.destroy');
        Route::get('contactos/{contacto}/pagos/create', 'crearPago')->middleware('can:deudores.create')->name('contactos.pagos.create');
        Route::post('contactos/{contacto}/pagos', 'guardarPago')->middleware('can:deudores.create')->name('contactos.pagos.store');
        Route::delete('deuda-pagos/{pago}', 'eliminarPago')->middleware('can:deudores.delete')->name('deuda-pagos.destroy');
    });

    // Eventos: dividir la cuenta de una comida o celebración
    Route::resource('eventos', EventoController::class)
        ->middlewareFor(['index', 'show'], 'can:eventos.view')
        ->middlewareFor(['create', 'store'], 'can:eventos.create')
        ->middlewareFor(['edit', 'update'], 'can:eventos.edit')
        ->middlewareFor('destroy', 'can:eventos.delete');
    Route::prefix('eventos/{evento}')->name('eventos.')->controller(EventoController::class)->scopeBindings()->group(function () {
        Route::get('imagen', 'imagen')->middleware('can:eventos.view')->name('imagen');
        Route::get('foto', 'foto')->middleware('can:eventos.view')->name('foto');
        Route::get('participantes/{participante}/cobro', 'cobroForm')->middleware('can:eventos.edit')->name('cobro.create');
        Route::post('participantes/{participante}/cobro', 'cobrar')->middleware('can:eventos.edit')->name('cobro.store');
        Route::get('participantes/{participante}/pagado', 'pagadoForm')->middleware('can:eventos.edit')->name('pagado.create');
        Route::post('participantes/{participante}/pagado', 'marcarPagado')->middleware('can:eventos.edit')->name('pagado.store');
        Route::delete('participantes/{participante}/pagado', 'desmarcarPagado')->middleware('can:eventos.edit')->name('pagado.destroy');
    });

    // Ingresos con desglose (sueldos, servicios profesionales…)
    Route::resource('ingresos', IngresoController::class)->parameters(['ingresos' => 'fuente'])
        ->middlewareFor(['index', 'show'], 'can:ingresos.view')
        ->middlewareFor(['create', 'store'], 'can:ingresos.create')
        ->middlewareFor(['edit', 'update'], 'can:ingresos.edit')
        ->middlewareFor('destroy', 'can:ingresos.delete');
    Route::controller(IngresoController::class)->group(function () {
        Route::get('ingresos/{fuente}/recibos/create', 'crearRecibo')->middleware('can:ingresos.create')->name('ingresos.recibos.create');
        Route::post('ingresos/{fuente}/recibos', 'guardarRecibo')->middleware('can:ingresos.create')->name('ingresos.recibos.store');
        Route::delete('recibos/{ingreso}', 'eliminarRecibo')->middleware('can:ingresos.delete')->name('recibos.destroy');
    });

    // Préstamos (lo que debemos)
    Route::resource('prestamos', PrestamoController::class)
        ->middlewareFor(['index', 'show'], 'can:prestamos.view')
        ->middlewareFor(['create', 'store'], 'can:prestamos.create')
        ->middlewareFor(['edit', 'update'], 'can:prestamos.edit')
        ->middlewareFor('destroy', 'can:prestamos.delete');
    Route::controller(PrestamoController::class)->group(function () {
        Route::get('prestamos/{prestamo}/simular', 'simular')->middleware('can:prestamos.view')->name('prestamos.simular');
        Route::get('prestamos/{prestamo}/pagos/create', 'crearPago')->middleware('can:prestamos.create')->name('prestamos.pagos.create');
        Route::post('prestamos/{prestamo}/pagos', 'guardarPago')->middleware('can:prestamos.create')->name('prestamos.pagos.store');
        Route::delete('prestamo-pagos/{pago}', 'eliminarPago')->middleware('can:prestamos.delete')->name('prestamo-pagos.destroy');
    });

    // Reportes: ver exige reportes.view; descargar, reportes.export
    Route::controller(ReporteController::class)->prefix('reportes')->name('reportes.')->group(function () {
        Route::get('/', 'show')->middleware('can:reportes.view')->name('index');
        Route::get('{reporte}/exportar', 'exportar')->middleware('can:reportes.export')->name('exportar')->whereIn('reporte', ReporteRequest::REPORTES);
        Route::get('{reporte}', 'show')->middleware('can:reportes.view')->name('show')->whereIn('reporte', ReporteRequest::REPORTES);
    });

    // Hogar: miembros que comparten el fondo
    Route::prefix('hogar')->name('hogar.')->controller(HogarController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:hogar.view')->name('index');
        Route::patch('/', 'update')->middleware('can:hogar.edit')->name('update');
        Route::patch('tope', 'tope')->middleware('can:compromisos.edit')->name('tope');
        Route::post('invitaciones', 'invitar')->middleware('can:hogar.edit')->name('invitar');
        Route::delete('invitaciones/{invitacion}', 'cancelar')->middleware('can:hogar.edit')->name('cancelar');
        Route::post('invitaciones/{invitacion}/aceptar', 'aceptar')->middleware('can:hogar.view')->name('aceptar');
        Route::post('invitaciones/{invitacion}/rechazar', 'rechazar')->middleware('can:hogar.view')->name('rechazar');
        Route::post('salir', 'salir')->middleware('can:hogar.view')->name('salir');
        Route::delete('miembros/{miembro}', 'quitar')->middleware('can:hogar.edit')->name('quitar');
    });
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit'); // Asumimos que profile.view lo tiene todos
    // Proyecciones: escenarios para salir de deudas, simulados sobre los datos reales
    Route::resource('proyecciones', ProyeccionController::class)->except('show')->parameters(['proyecciones' => 'proyeccion'])
        ->middlewareFor('index', 'can:proyecciones.view')
        ->middlewareFor(['create', 'store'], 'can:proyecciones.create')
        ->middlewareFor(['edit', 'update'], 'can:proyecciones.edit')
        ->middlewareFor('destroy', 'can:proyecciones.delete');
    // Avisos de la campana: abrir uno lo marca como visto; o marcarlos todos
    Route::get('avisos/{clave}', function (string $clave) {
        return redirect(app(DashboardService::class)->abrirAviso(request()->user(), $clave) ?? route('dashboard'));
    })->where('clave', '[0-9a-f]{16}')->name('avisos.abrir');
    Route::post('avisos/vistos', function () {
        app(DashboardService::class)->marcarVistos(request()->user());

        return response()->json(['success' => true]);
    })->name('avisos.vistos');
    Route::get('/notificaciones', function () {
        $notificaciones = request()->user()->notifications()->latest()->paginate(20);
        request()->user()->unreadNotifications->markAsRead();

        return view('notificaciones.index', compact('notificaciones'));
    })->name('notifications.index');

    // Protegemos la actualización con el permiso específico
    Route::patch('/profile', [ProfileController::class, 'update'])
        ->name('profile.update');

    Route::patch('/profile/avatar', [ProfileController::class, 'updateAvatar'])
        ->name('profile.avatar.update');

    // Protegemos la eliminación (solo Admin o quien tenga el permiso)
    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->name('profile.destroy');

    Route::get('categorias/export', [CategoriaPersonalController::class, 'export'])
        ->middleware('can:categorias.export')->name('categorias.export');
    Route::get('categorias', [CategoriaPersonalController::class, 'index'])
        ->middleware('can:categorias.view')->name('categorias.index');
    Route::get('categorias/create', [CategoriaPersonalController::class, 'create'])
        ->middleware('can:categorias.create')->name('categorias.create');
    Route::post('categorias', [CategoriaPersonalController::class, 'store'])
        ->middleware('can:categorias.create')->name('categorias.store');
    Route::get('categorias/{categoria}/edit', [CategoriaPersonalController::class, 'edit'])
        ->middleware('can:categorias.edit')->name('categorias.edit');
    Route::put('categorias/{categoria}', [CategoriaPersonalController::class, 'update'])
        ->middleware('can:categorias.edit')->name('categorias.update');
    Route::delete('categorias/{categoria}', [CategoriaPersonalController::class, 'destroy'])
        ->middleware('can:categorias.delete')->name('categorias.destroy');
    Route::get('efectivo/export', [MovimientoEfectivoController::class, 'export'])
        ->middleware('can:efectivo.export')->name('efectivo.export');
    Route::get('efectivo', [MovimientoEfectivoController::class, 'index'])
        ->middleware('can:efectivo.view')->name('efectivo.index');
    // Ir a un movimiento (efectivo, cuenta o tarjeta) en su pantalla, ciclo y página; el permiso se revisa según la clase
    Route::get('movimientos/{clase}/{id}', IrAMovimientoController::class)
        ->whereIn('clase', ['efectivo', 'cuenta', 'tarjeta'])->whereNumber('id')->name('movimientos.ver');
    Route::get('efectivo/create', [MovimientoEfectivoController::class, 'create'])
        ->middleware('can:efectivo.create')->name('efectivo.create');
    Route::post('efectivo', [MovimientoEfectivoController::class, 'store'])
        ->middleware('can:efectivo.create')->name('efectivo.store');
    Route::get('efectivo/{movimiento}/edit', [MovimientoEfectivoController::class, 'edit'])
        ->middleware('can:efectivo.edit')->name('efectivo.edit');
    Route::put('efectivo/{movimiento}', [MovimientoEfectivoController::class, 'update'])
        ->middleware('can:efectivo.edit')->name('efectivo.update');
    Route::delete('efectivo/{movimiento}', [MovimientoEfectivoController::class, 'destroy'])
        ->middleware('can:efectivo.delete')->name('efectivo.destroy');
});

// Rutas de Configuración del Sistema: cada acción exige su propio permiso ("ver" da acceso a la pantalla)
Route::middleware(['auth', 'verified'])->prefix('configuracion')->name('admin.')->group(function () {

    // Gestión de Usuarios
    Route::get('usuarios/export', [UserManagementController::class, 'export'])
        ->middleware('can:users.export')->name('usuarios.export');
    Route::resource('usuarios', UserManagementController::class)->except('show')
        ->middlewareFor('index', 'can:users.view')
        ->middlewareFor(['create', 'store'], 'can:users.create')
        ->middlewareFor(['edit', 'update'], 'can:users.edit')
        ->middlewareFor('destroy', 'can:users.delete');

    // Gestión de Roles y Permisos
    Route::get('roles/export', [RoleManagementController::class, 'export'])
        ->middleware('can:roles.export')->name('roles.export');
    Route::resource('roles', RoleManagementController::class)->except('show')
        ->middlewareFor('index', 'can:roles.view')
        ->middlewareFor(['create', 'store'], 'can:roles.create')
        ->middlewareFor(['edit', 'update'], 'can:roles.edit')
        ->middlewareFor('destroy', 'can:roles.delete');

    // ============================================
    // CATÁLOGOS DEL SISTEMA
    // ============================================
    Route::prefix('catalogos')->name('catalogos.')->group(function () {
        $catalogos = [
            // [ruta, controlador, parámetro, prefijo del permiso]
            ['monedas', MonedaController::class, 'moneda', 'monedas'],
            ['bancos', BancoController::class, 'banco', 'bancos'],
            ['tipos-cuenta', TipoCuentaController::class, 'tipoCuenta', 'tipos_cuenta'],
            ['marcas-red', MarcaRedController::class, 'marcaRed', 'marcas-red'],
        ];

        foreach ($catalogos as [$uri, $controller, $param, $permiso]) {
            Route::get($uri, [$controller, 'index'])->name("{$uri}.index")->middleware("can:{$permiso}.view");
            Route::get("{$uri}/create", [$controller, 'create'])->name("{$uri}.create")->middleware("can:{$permiso}.create");
            Route::post($uri, [$controller, 'store'])->name("{$uri}.store")->middleware("can:{$permiso}.create");
            Route::get("{$uri}/{{$param}}/edit", [$controller, 'edit'])->name("{$uri}.edit")->middleware("can:{$permiso}.edit");
            Route::put("{$uri}/{{$param}}", [$controller, 'update'])->name("{$uri}.update")->middleware("can:{$permiso}.edit");
            Route::delete("{$uri}/{{$param}}", [$controller, 'destroy'])->name("{$uri}.destroy")->middleware("can:{$permiso}.delete");
        }

        // Catálogos simples con un CRUD genérico (App\Support\CatalogosAdmin)
        foreach (CatalogosAdmin::DEFINICIONES as $uri => $def) {
            $permiso = $def['permiso'];
            Route::controller(CatalogoGenericoController::class)->group(function () use ($uri, $permiso) {
                Route::get($uri, 'index')->defaults('catalogo', $uri)->name("{$uri}.index")->middleware("can:{$permiso}.view");
                Route::get("{$uri}/create", 'create')->defaults('catalogo', $uri)->name("{$uri}.create")->middleware("can:{$permiso}.create");
                Route::post($uri, 'store')->defaults('catalogo', $uri)->name("{$uri}.store")->middleware("can:{$permiso}.create");
                Route::get("{$uri}/{id}/edit", 'edit')->defaults('catalogo', $uri)->name("{$uri}.edit")->middleware("can:{$permiso}.edit")->whereNumber('id');
                Route::put("{$uri}/{id}", 'update')->defaults('catalogo', $uri)->name("{$uri}.update")->middleware("can:{$permiso}.edit")->whereNumber('id');
                Route::delete("{$uri}/{id}", 'destroy')->defaults('catalogo', $uri)->name("{$uri}.destroy")->middleware("can:{$permiso}.delete")->whereNumber('id');
            });
        }
    });
});

// Rutas para autenticación social
Route::get('/auth/google', [SocialAuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::get('/auth/google/callback', [SocialAuthController::class, 'handleGoogleCallback']);

require __DIR__.'/auth.php';
