<?php

use App\Controllers\AuxController;
use App\Controllers\HealthCheckController;
use Illuminate\Support\Facades\Route;

// Mantiene los contenedores despiertos y valida que la base de datos responde.
Route::get('/health', [HealthCheckController::class, 'check']);

Route::middleware('auth.jwt.custom')->group(function () {
    Route::prefix('aux')->group(function () {
        Route::controller(AuxController::class)->group(function () {
            // almacenes
            Route::get('/almacenes', 'get_almacenes');

            // personal externo
            Route::get('/personal-externo', 'get_personal_externo');
            Route::post('/personal-externo', 'crear_personal_externo');

            // lotes disponibles de un almacen
            Route::get('/lotes', 'get_lotes_disponibles');

            // empleados
            Route::get('/empleados', 'get_empleados');
            Route::post('/empleados', 'crear_empleado');

            // areas y cargos
            Route::get('/areas', 'get_areas');
            Route::get('/cargos', 'get_cargos');

            // roles
            Route::get('/roles-disponibles', 'get_roles_disponibles');

            // bancos
            Route::get('/bancos', 'get_bancos');
            Route::post('/bancos', 'crear_banco');

            // unidades de medida
            Route::get('/unidades-medida', 'get_unidades_medida');
            Route::post('/unidades-medida', 'crear_unidad_medida');

            // categorias
            Route::get('/categorias', 'get_categorias');
            Route::post('/categorias', 'crear_categoria');

            // proveedores
            Route::get('/proveedores', 'get_proveedores');
            Route::post('/proveedores', 'crear_proveedor');

            // agencias de transporte
            Route::get('/agencias-transporte', 'get_agencias_transporte');
            Route::post('/agencias-transporte', 'crear_agencia_transporte');

            // empresas
            Route::get('/empresas', 'get_empresas');
            Route::get('/oficinas', 'get_oficinas');
            Route::get('/cuentas-empresa', 'get_cuentas_empresa');
            Route::post('/cuentas-empresa', 'crear_cuenta_empresa');

            // cuentas bancarias de proveedores (catalogo Compra de Carbon)
            Route::get('/cuentas-proveedor', 'get_cuentas_proveedor');

            // productos
            Route::get('/productos', 'get_productos');
            Route::post('/productos', 'crear_producto');

            // minas
            Route::get('/minas', 'get_minas');

            // marcas
            Route::get('/marcas', 'get_marcas');
            Route::post('/marcas', 'crear_marca');

            // transportistas (catalogo modulo Compra de Carbon)
            Route::get('/transportistas', 'get_transportistas');
            Route::post('/transportistas', 'crear_transportista');
            Route::put('/transportistas/{id_transportista}', 'actualizar_transportista');
            Route::delete('/transportistas/{id_transportista}', 'eliminar_transportista');

            // cuentas bancarias de transportista (catalogo modulo Compra de Carbon)
            Route::get('/cuentas-transportista', 'get_cuentas_transportista');
            Route::post('/cuentas-transportista', 'crear_cuenta_transportista');
            Route::put('/cuentas-transportista/{id_cuenta_bancaria}', 'actualizar_cuenta_transportista');

            // tarifas de carbon (catalogo modulo Compra de Carbon)
            Route::get('/tarifas-carbon', 'get_tarifas_carbon');
            Route::post('/tarifas-carbon', 'crear_tarifa_carbon');

            // vehiculos de carbon (catalogo modulo Venta de Carbon)
            Route::get('/vehiculos-carbon', 'get_vehiculos_carbon');
            Route::post('/vehiculos-carbon', 'crear_vehiculo_carbon');

            // stock de carbon por almacen / tipo / calidad
            Route::get('/stock-carbon', 'get_stock_carbon');

            // activos fijos disponibles
            Route::get('/activos-disponibles', 'get_activos_disponibles');

            // labores
            Route::get('/labores', 'get_labores');

            // contratistas
            Route::get('/contratistas', 'get_contratistas');
            Route::post('/contratistas', 'crear_contratista');

            // lotes de mineral
            Route::get('/lotes-mineral', 'get_lotes_mineral');

            // contratos de empleado (catálogos)
            Route::get('/tipos-contrato', 'get_tipos_contrato');
            Route::get('/periodos-duracion', 'get_periodos_duracion');

            // ubicación geográfica del Perú (catálogos de solo lectura)
            Route::get('/departamentos', 'get_departamentos');
            Route::get('/provincias', 'get_provincias');
            Route::get('/distritos', 'get_distritos');
        });
    });
});
