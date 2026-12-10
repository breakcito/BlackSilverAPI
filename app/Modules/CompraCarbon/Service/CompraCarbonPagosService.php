<?php

namespace App\Modules\CompraCarbon\Service;

use App\Modules\CompraCarbon\Data\CompraCarbonData;
use App\Modules\CompraCarbon\Data\CompraCarbonPagosData;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\UploadedFile;

class CompraCarbonPagosService
{
    private const CARPETA_COMPROBANTES_PROV = 'comprobantes-compra-carbon';
    private const CARPETA_PAGOS_PROV = 'pagos-compra-carbon';
    private const CARPETA_COMPROBANTES_TRANS = 'comprobantes-transporte-carbon';
    private const CARPETA_PAGOS_TRANS = 'pagos-transporte-carbon';

    /**
     * Registra el comprobante de compra entregado por el proveedor.
     * @param array<string, mixed> $payload
     * @param array<int, UploadedFile> $archivos
     */
    public static function registrar_comprobante_proveedor(
        int $id_compra_carbon,
        array $payload,
        int $id_empleado,
        array $archivos = []
    ): array {
        $compra = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);
        if ($compra['cabecera'] === null) {
            return ApiResponse::error('Compra no encontrada');
        }

        if (empty($compra['cabecera']->aplica_igv)) {
            return ApiResponse::error('Esta compra no aplica IGV, los pagos se efectúan directamente sin comprobante');
        }

        $idsCargas = $payload['ids_cargas'] ?? [];
        if (empty($idsCargas) || !is_array($idsCargas)) {
            return ApiResponse::error('Debe seleccionar al menos una carga para este comprobante');
        }

        $evidencias = [];
        if (!empty($archivos)) {
            $evidencias = ArchivoHelper::guardarArchivos(self::CARPETA_COMPROBANTES_PROV, $archivos);
        }

        try {
            $idComprobante = CompraCarbonPagosData::registrar_comprobante_proveedor([
                'id_compra_carbon' => $id_compra_carbon,
                'id_empleado_registro' => $id_empleado,
                'codigo_comprobante' => (string) $payload['codigo_comprobante'],
                'fecha_emision' => (string) $payload['fecha_emision'],
                'observacion' => $payload['observacion'] ?? null,
                'evidencias' => $evidencias,
                'ids_cargas' => array_map('intval', $idsCargas),
                'anticipos' => $payload['anticipos'] ?? [],
            ]);

            $comprobante = CompraCarbonData::get_comprobante_proveedor_by_id($idComprobante);

            return ApiResponse::success([
                'id_comprobante_compra_carbon' => $idComprobante,
                'comprobante' => $comprobante,
                'ids_cargas' => array_map('intval', $idsCargas),
            ], 'Comprobante del proveedor registrado satisfactoriamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Registra un pago al proveedor (contra comprobante o directo si no aplica IGV).
     * @param array<string, mixed> $payload
     * @param array<int, UploadedFile> $archivos
     */
    public static function registrar_pago_proveedor(
        int $id_compra_carbon,
        array $payload,
        int $id_empleado,
        array $archivos = []
    ): array {
        $compra = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);
        if ($compra['cabecera'] === null) {
            return ApiResponse::error('Compra no encontrada');
        }

        $aplicaIgv = !empty($compra['cabecera']->aplica_igv);
        $idComprobante = isset($payload['id_comprobante_compra_carbon']) && (int) $payload['id_comprobante_compra_carbon'] > 0
            ? (int) $payload['id_comprobante_compra_carbon']
            : null;

        if ($aplicaIgv && $idComprobante === null) {
            return ApiResponse::error('Para compras con IGV el pago debe estar sujeto a un comprobante');
        }

        $evidencias = [];
        if (!empty($archivos)) {
            $evidencias = ArchivoHelper::guardarArchivos(self::CARPETA_PAGOS_PROV, $archivos);
        }

        try {
            $idsCargas = isset($payload['ids_cargas']) && is_array($payload['ids_cargas']) ? array_map('intval', $payload['ids_cargas']) : [];

            $idPago = CompraCarbonPagosData::registrar_pago_proveedor([
                'id_compra_carbon' => $id_compra_carbon,
                'id_comprobante_compra_carbon' => $idComprobante,
                'id_cuenta_bancaria_empresa' => isset($payload['id_cuenta_bancaria_empresa']) && (int) $payload['id_cuenta_bancaria_empresa'] > 0
                    ? (int) $payload['id_cuenta_bancaria_empresa']
                    : null,
                'id_cuenta_bancaria_proveedor' => isset($payload['id_cuenta_bancaria_proveedor']) && (int) $payload['id_cuenta_bancaria_proveedor'] > 0
                    ? (int) $payload['id_cuenta_bancaria_proveedor']
                    : null,
                'id_empleado_registro' => $id_empleado,
                'medio_pago' => (string) $payload['medio_pago'],
                'numero_operacion' => $payload['numero_operacion'] ?? null,
                'fecha_hora_pago' => (string) $payload['fecha_hora_pago'],
                'es_para_detraccion' => !empty($payload['es_para_detraccion']),
                'observacion' => $payload['observacion'] ?? null,
                'evidencias' => $evidencias,
                'monto_pagado' => (float) $payload['monto_pagado'],
                'ids_cargas' => $idsCargas,
                'anticipos' => $payload['anticipos'] ?? [],
            ]);

            $pago = CompraCarbonData::get_pago_proveedor_by_id($idPago);
            $comprobante = $idComprobante !== null ? CompraCarbonData::get_comprobante_proveedor_by_id($idComprobante) : null;

            return ApiResponse::success([
                'id_pago_compra_carbon' => $idPago,
                'pago' => $pago,
                'comprobante' => $comprobante,
                'ids_cargas_pagadas' => $idsCargas,
            ], 'Pago al proveedor registrado con éxito');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Registra el comprobante de transporte / flete.
     * @param array<string, mixed> $payload
     * @param array<int, UploadedFile> $archivos
     */
    public static function registrar_comprobante_transporte(
        int $id_compra_carbon,
        array $payload,
        int $id_empleado,
        array $archivos = []
    ): array {
        $idsCargas = $payload['ids_cargas'] ?? [];
        if (empty($idsCargas) || !is_array($idsCargas)) {
            return ApiResponse::error('Debe seleccionar las cargas asociadas a este flete');
        }

        $evidencias = [];
        if (!empty($archivos)) {
            $evidencias = ArchivoHelper::guardarArchivos(self::CARPETA_COMPROBANTES_TRANS, $archivos);
        }

        try {
            $idComprobante = CompraCarbonPagosData::registrar_comprobante_transporte([
                'id_compra_carbon' => $id_compra_carbon,
                'id_empleado_registro' => $id_empleado,
                'id_transportista' => (int) $payload['id_transportista'],
                'codigo_comprobante' => (string) $payload['codigo_comprobante'],
                'fecha_emision' => (string) $payload['fecha_emision'],
                'observacion' => $payload['observacion'] ?? null,
                'evidencias' => $evidencias,
                'ids_cargas' => array_map('intval', $idsCargas),
            ]);

            $comprobante = CompraCarbonData::get_comprobante_transporte_by_id($idComprobante);

            return ApiResponse::success([
                'id_comprobante_transporte_carbon' => $idComprobante,
                'comprobante' => $comprobante,
                'ids_cargas' => array_map('intval', $idsCargas),
            ], 'Comprobante de transporte registrado exitosamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Registra un pago de transporte / flete.
     * @param array<string, mixed> $payload
     * @param array<int, UploadedFile> $archivos
     */
    public static function registrar_pago_transporte(
        int $id_compra_carbon,
        array $payload,
        int $id_empleado,
        array $archivos = []
    ): array {
        $evidencias = [];
        if (!empty($archivos)) {
            $evidencias = ArchivoHelper::guardarArchivos(self::CARPETA_PAGOS_TRANS, $archivos);
        }

        try {
            $idCmpTrans = (int) $payload['id_comprobante_transporte_carbon'];

            $idPago = CompraCarbonPagosData::registrar_pago_transporte([
                'id_compra_carbon' => $id_compra_carbon,
                'id_comprobante_transporte_carbon' => $idCmpTrans,
                'id_cuenta_bancaria_empresa' => (int) $payload['id_cuenta_bancaria_empresa'],
                'id_cuenta_bancaria_transportista' => isset($payload['id_cuenta_bancaria_transportista']) && (int) $payload['id_cuenta_bancaria_transportista'] > 0
                    ? (int) $payload['id_cuenta_bancaria_transportista']
                    : null,
                'id_empleado_registro' => $id_empleado,
                'medio_pago' => (string) $payload['medio_pago'],
                'numero_operacion' => $payload['numero_operacion'] ?? null,
                'fecha_hora_pago' => (string) $payload['fecha_hora_pago'],
                'es_para_detraccion' => !empty($payload['es_para_detraccion']),
                'observacion' => $payload['observacion'] ?? null,
                'evidencias' => $evidencias,
                'monto_pagado' => (float) $payload['monto_pagado'],
            ]);

            $pago = CompraCarbonData::get_pago_transporte_by_id($idPago);
            $comprobante = CompraCarbonData::get_comprobante_transporte_by_id($idCmpTrans);

            return ApiResponse::success([
                'id_pago_transporte_carbon' => $idPago,
                'pago' => $pago,
                'comprobante' => $comprobante,
            ], 'Pago de flete registrado satisfactoriamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Actualiza un comprobante de proveedor.
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_comprobante_proveedor(
        int $id_compra_carbon,
        int $id_comprobante,
        array $payload
    ): array {
        try {
            CompraCarbonPagosData::actualizar_comprobante_proveedor($id_compra_carbon, $id_comprobante, $payload);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Comprobante del proveedor actualizado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Elimina un comprobante de proveedor si no tiene pagos.
     */
    public static function eliminar_comprobante_proveedor(int $id_compra_carbon, int $id_comprobante): array
    {
        try {
            CompraCarbonPagosData::eliminar_comprobante_proveedor($id_compra_carbon, $id_comprobante);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Comprobante del proveedor eliminado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Actualiza un comprobante de transporte.
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_comprobante_transporte(
        int $id_compra_carbon,
        int $id_comprobante,
        array $payload
    ): array {
        try {
            CompraCarbonPagosData::actualizar_comprobante_transporte($id_compra_carbon, $id_comprobante, $payload);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Comprobante de transporte actualizado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Elimina un comprobante de transporte si no tiene pagos.
     */
    public static function eliminar_comprobante_transporte(int $id_compra_carbon, int $id_comprobante): array
    {
        try {
            CompraCarbonPagosData::eliminar_comprobante_transporte($id_compra_carbon, $id_comprobante);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Comprobante de transporte eliminado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Actualiza un pago al proveedor y recalcula avances/estados.
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_pago_proveedor(
        int $id_compra_carbon,
        int $id_pago,
        array $payload
    ): array {
        try {
            CompraCarbonPagosData::actualizar_pago_proveedor($id_compra_carbon, $id_pago, $payload);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Pago al proveedor actualizado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Elimina un pago al proveedor y recalcula avances/estados.
     */
    public static function eliminar_pago_proveedor(int $id_compra_carbon, int $id_pago): array
    {
        try {
            CompraCarbonPagosData::eliminar_pago_proveedor($id_compra_carbon, $id_pago);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Pago al proveedor eliminado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Actualiza un pago de transporte y recalcula avances/estados.
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_pago_transporte(
        int $id_compra_carbon,
        int $id_pago,
        array $payload
    ): array {
        try {
            CompraCarbonPagosData::actualizar_pago_transporte($id_compra_carbon, $id_pago, $payload);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Pago de transporte actualizado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Elimina un pago de transporte y recalcula avances/estados.
     */
    public static function eliminar_pago_transporte(int $id_compra_carbon, int $id_pago): array
    {
        try {
            CompraCarbonPagosData::eliminar_pago_transporte($id_compra_carbon, $id_pago);
            $detalle = CompraCarbonData::get_compra_con_detalles($id_compra_carbon);

            return ApiResponse::success($detalle, 'Pago de transporte eliminado correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }
}
