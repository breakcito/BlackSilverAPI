<?php

use App\Modules\CompraCarbon\Controller\CompraCarbonComprobantesController;
use App\Modules\CompraCarbon\Controller\CompraCarbonController;
use App\Modules\CompraCarbon\Controller\CompraCarbonPagosController;
use App\Modules\CompraCarbon\Controller\CompraCarbonReporteController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.jwt.custom')->group(function () {
    // Reporte de "Registro de Compras" (Control de Compras) por anio.
    // Se declara ANTES del grupo con `{id_compra_carbon}` para que "reporte"
    // no se interprete como un id de compra.
    Route::prefix('compras-carbon')->controller(CompraCarbonReporteController::class)->group(function () {
        Route::get('/reporte', 'get_reporte');
    });

    Route::prefix('compras-carbon')->controller(CompraCarbonController::class)->group(function () {
        Route::get('/', 'get_compras');
        Route::post('/', 'crear_compra');
        Route::get('{id_compra_carbon}', 'get_compra_con_detalles');
        Route::put('{id_compra_carbon}', 'actualizar_compra');
        Route::delete('{id_compra_carbon}', 'eliminar_compra');
        Route::post('{id_compra_carbon}/cargas', 'registrar_cargas');
        Route::put('{id_compra_carbon}/cargas/{id_carga_compra_carbon}', 'actualizar_carga');
        Route::delete('{id_compra_carbon}/cargas/{id_carga_compra_carbon}', 'eliminar_carga');
        Route::post('{id_compra_carbon}/cerrar', 'cerrar_compra');
        Route::post('{id_compra_carbon}/anular', 'anular_compra');
    });

    Route::middleware('auth.jwt.custom')
        ->prefix('compras-carbon/{id_compra_carbon}')
        ->group(function () {
            // Comprobantes
            Route::controller(CompraCarbonComprobantesController::class)->group(function () {
                Route::post('comprobantes-proveedor', 'registrar_comprobante_proveedor');
                Route::put('comprobantes-proveedor/{id_comprobante_compra_carbon}', 'actualizar_comprobante_proveedor');
                Route::delete('comprobantes-proveedor/{id_comprobante_compra_carbon}', 'eliminar_comprobante_proveedor');
                Route::post('comprobantes-transporte', 'registrar_comprobante_transporte');
                Route::put('comprobantes-transporte/{id_comprobante_transporte_carbon}', 'actualizar_comprobante_transporte');
                Route::delete('comprobantes-transporte/{id_comprobante_transporte_carbon}', 'eliminar_comprobante_transporte');
            });

            // Pagos
            Route::controller(CompraCarbonPagosController::class)->group(function () {
                Route::post('pagos-proveedor', 'registrar_pago_proveedor');
                Route::put('pagos-proveedor/{id_pago_compra_carbon}', 'actualizar_pago_proveedor');
                Route::delete('pagos-proveedor/{id_pago_compra_carbon}', 'eliminar_pago_proveedor');
                Route::post('pagos-transporte', 'registrar_pago_transporte');
                Route::put('pagos-transporte/{id_pago_transporte_carbon}', 'actualizar_pago_transporte');
                Route::delete('pagos-transporte/{id_pago_transporte_carbon}', 'eliminar_pago_transporte');
            });
        });
});