<?php

namespace App\Modules\VentaMineral\Service;

use App\Modules\VentaMineral\Data\VentaMineralAnalisisLiquidacionData;
use App\Modules\VentaMineral\Data\VentaMineralComprobanteData;
use App\Modules\VentaMineral\Data\VentaMineralData;
use App\Shared\Enums\VentaMineral\AsumidoPorAnalisis;
use App\Shared\Enums\VentaMineral\ElementoQuimicoMineral;
use App\Shared\Enums\VentaMineral\MedioPagoDespacho;
use App\Shared\Enums\VentaMineral\UnidadMedidaLeyMineral;
use App\Shared\Enums\VentaMineral\UnidadMedidaPrecioMineral;
use App\Shared\Helpers\CalculosDespacho;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\DB;

/**
 * Orquestacion de los analisis de laboratorio y de las liquidaciones de
 * mineral.
 */
class VentaMineralAnalisisLiquidacionService
{
    /**
     * Registra un analisis de laboratorio del despacho.
     *
     * @param array<string, mixed> $payload
     */
    public static function registrar_analisis(int $id_despacho_mineral, array $payload, int $id_empleado): array
    {
        $despacho = VentaMineralData::get_despacho($id_despacho_mineral);

        if ($despacho === null) {
            return ApiResponse::error('Despacho no encontrado', 404);
        }

        $error = self::validar_analisis($payload, $despacho);
        if ($error !== null) {
            return ApiResponse::error($error);
        }

        $idAnalisis = VentaMineralAnalisisLiquidacionData::registrar_analisis([
            'id_lote_mineral' => $despacho->id_lote_mineral,
            'id_despacho_mineral' => $id_despacho_mineral,
            'id_laboratorio' => $payload['id_laboratorio'] ?? null,
            'id_cliente' => $payload['id_cliente'] ?? null,
            'id_empleado_registro' => $id_empleado,
            'asumido_por' => (string) $payload['asumido_por'],
            'codigo_laboratorio' => $payload['codigo_laboratorio'] ?? null,
            'codigo_cliente' => self::resolver_codigo_cliente($payload, $despacho),
            'fecha_analisis' => $payload['fecha_analisis'] ?? null,
            'evidencias' => $payload['evidencias'] ?? null,
            'porcentaje_humedad' => $payload['porcentaje_humedad'] ?? 0,
            'ley_oro' => $payload['ley_oro'] ?? 0,
            'ley_plata' => $payload['ley_plata'] ?? 0,
            'ley_cobre' => $payload['ley_cobre'] ?? 0,
            'ley_zinc' => $payload['ley_zinc'] ?? 0,
            'ley_arsenico' => $payload['ley_arsenico'] ?? 0,
            'ley_hierro' => $payload['ley_hierro'] ?? 0,
            'ley_plomo' => $payload['ley_plomo'] ?? 0,
            'costo_servicio' => $payload['costo_servicio'] ?? 0,
        ]);

        $analisis = VentaMineralAnalisisLiquidacionData::get_analisis_by_id($idAnalisis);

        return ApiResponse::success($analisis, 'Analisis registrado correctamente');
    }

    /**
     * Edita un analisis de laboratorio.
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_analisis(int $id_analisis_laboratorio, array $payload): array
    {
        $analisis = VentaMineralAnalisisLiquidacionData::get_analisis_by_id($id_analisis_laboratorio);

        if ($analisis === null) {
            return ApiResponse::error('Analisis no encontrado', 404);
        }

        $despacho = VentaMineralData::get_despacho((int) $analisis->id_despacho_mineral);

        if ($despacho === null) {
            return ApiResponse::error('Despacho no encontrado', 404);
        }

        $error = self::validar_analisis($payload, $despacho);
        if ($error !== null) {
            return ApiResponse::error($error);
        }

        if (!empty($analisis->id_pago_comprobante_analisis_despacho)) {
            return ApiResponse::error(
                'No se puede editar el analisis: ya tiene un pago directo registrado.',
                409
            );
        }

        $comprobanteId = $analisis->id_comprobante_analisis_despacho;
        if ($comprobanteId !== null
            && VentaMineralComprobanteData::contar_pagos('analisis', (int) $comprobanteId) > 0
        ) {
            return ApiResponse::error(
                'No se puede editar el analisis: su comprobante ya tiene pagos registrados.',
                409
            );
        }

        VentaMineralAnalisisLiquidacionData::actualizar_analisis([
            'id_analisis_laboratorio' => $id_analisis_laboratorio,
            'id_laboratorio' => $payload['id_laboratorio'] ?? null,
            'id_cliente' => $payload['id_cliente'] ?? null,
            'asumido_por' => (string) $payload['asumido_por'],
            'codigo_laboratorio' => $payload['codigo_laboratorio'] ?? null,
            'codigo_cliente' => self::resolver_codigo_cliente($payload, $despacho),
            'fecha_analisis' => $payload['fecha_analisis'] ?? null,
            'porcentaje_humedad' => $payload['porcentaje_humedad'] ?? 0,
            'ley_oro' => $payload['ley_oro'] ?? 0,
            'ley_plata' => $payload['ley_plata'] ?? 0,
            'ley_cobre' => $payload['ley_cobre'] ?? 0,
            'ley_zinc' => $payload['ley_zinc'] ?? 0,
            'ley_arsenico' => $payload['ley_arsenico'] ?? 0,
            'ley_hierro' => $payload['ley_hierro'] ?? 0,
            'ley_plomo' => $payload['ley_plomo'] ?? 0,
            'costo_servicio' => $payload['costo_servicio'] ?? 0,
        ] + (array_key_exists('evidencias', $payload) ? ['evidencias' => $payload['evidencias']] : []));

        if ($comprobanteId !== null) {
            self::recalcular_comprobante_analisis((int) $comprobanteId);
        }

        $actualizado = VentaMineralAnalisisLiquidacionData::get_analisis_by_id($id_analisis_laboratorio);

        return ApiResponse::success($actualizado, 'Analisis actualizado correctamente');
    }

    /**
     * Elimina un analisis de laboratorio.
     */
    public static function eliminar_analisis(int $id_analisis_laboratorio): array
    {
        $analisis = VentaMineralAnalisisLiquidacionData::get_analisis_by_id($id_analisis_laboratorio);

        if ($analisis === null) {
            return ApiResponse::error('Analisis no encontrado', 404);
        }

        if (!empty($analisis->id_pago_comprobante_analisis_despacho)) {
            return ApiResponse::error(
                'No se puede eliminar el analisis: ya tiene un pago directo registrado.',
                409
            );
        }

        $comprobanteId = $analisis->id_comprobante_analisis_despacho;

        if ($comprobanteId !== null) {
            if (VentaMineralComprobanteData::contar_pagos('analisis', (int) $comprobanteId) > 0) {
                return ApiResponse::error(
                    'No se puede eliminar el analisis: su comprobante ya tiene pagos registrados.',
                    409
                );
            }

            VentaMineralAnalisisLiquidacionData::desasignar_analisis($id_analisis_laboratorio);
        }

        VentaMineralAnalisisLiquidacionData::eliminar_analisis($id_analisis_laboratorio);

        if ($comprobanteId !== null) {
            self::recalcular_comprobante_analisis((int) $comprobanteId);
        }

        return ApiResponse::success(null, 'Analisis eliminado correctamente');
    }

    /**
     * Registra un pago directo sobre uno o varios analisis de laboratorio
     * (cuando el laboratorio no entrega factura/comprobante).
     *
     * @param array<string, mixed> $payload
     */
    public static function registrar_pago_directo_analisis(
        int $id_despacho_mineral,
        array $payload,
        int $id_empleado
    ): array {
        if (VentaMineralData::get_despacho($id_despacho_mineral) === null) {
            return ApiResponse::error('Despacho no encontrado', 404);
        }

        $idsAnalisis = array_values(array_unique(array_map('intval', (array) ($payload['id_analisis'] ?? []))));
        if (empty($idsAnalisis)) {
            return ApiResponse::error('Debe seleccionar al menos un analisis para pagar');
        }

        $analisisDespacho = VentaMineralAnalisisLiquidacionData::get_analisis($id_despacho_mineral);
        $porId = [];
        foreach ($analisisDespacho as $item) {
            $porId[(int) $item->id_analisis_laboratorio] = $item;
        }

        $laboratorioId = null;
        foreach ($idsAnalisis as $idAnalisis) {
            $item = $porId[$idAnalisis] ?? null;
            if ($item === null) {
                return ApiResponse::error('Uno de los analisis no pertenece a este despacho');
            }

            if ($item->asumido_por !== AsumidoPorAnalisis::Propio->value) {
                return ApiResponse::error('Solo se pueden pagar directamente los analisis asumidos por la empresa');
            }

            if ($item->id_comprobante_analisis_despacho !== null) {
                return ApiResponse::error('Uno de los analisis ya esta asociado a un comprobante', 409);
            }

            if (!empty($item->id_pago_comprobante_analisis_despacho)) {
                return ApiResponse::error('Uno de los analisis ya tiene un pago directo registrado', 409);
            }

            $labActual = $item->id_laboratorio !== null ? (int) $item->id_laboratorio : 0;
            if ($laboratorioId === null) {
                $laboratorioId = $labActual;
            } elseif ($laboratorioId !== $labActual) {
                return ApiResponse::error('Todos los analisis del pago directo deben ser del mismo laboratorio');
            }
        }

        $medioPago = MedioPagoDespacho::tryFrom((string) ($payload['medio_pago'] ?? ''));
        if ($medioPago === null) {
            return ApiResponse::error('El medio de pago no es valido');
        }

        $numeroOperacion = trim((string) ($payload['numero_operacion'] ?? ''));
        if ($medioPago->exige_numero_operacion() && $numeroOperacion === '') {
            return ApiResponse::error(
                'El numero de operacion es obligatorio para transferencias y depositos'
            );
        }

        $montoPagado = round((float) ($payload['monto_pagado'] ?? 0), 2);
        if ($montoPagado <= 0) {
            return ApiResponse::error('El monto pagado debe ser mayor a 0');
        }

        $idPago = VentaMineralAnalisisLiquidacionData::registrar_pago_directo_analisis($idsAnalisis, [
            'id_cuenta_bancaria_empresa' => $payload['id_cuenta_bancaria_empresa'] ?? null,
            'id_empleado_registro' => $id_empleado,
            'medio_pago' => $medioPago->value,
            'numero_operacion' => $numeroOperacion,
            'fecha_hora_pago' => (string) $payload['fecha_hora_pago'],
            'monto_pagado' => $montoPagado,
            'observacion' => $payload['observacion'] ?? null,
            'evidencias' => $payload['evidencias'] ?? null,
        ]);

        return ApiResponse::success(
            ['id_pago' => $idPago, 'id_analisis' => $idsAnalisis],
            'Pago directo registrado correctamente'
        );
    }

    /**
     * Registra una liquidacion de mineral con sus elementos (detalles).
     *
     * @param array<string, mixed> $payload
     */
    public static function registrar_liquidacion(int $id_despacho_mineral, array $payload, int $id_empleado): array
    {
        if (VentaMineralData::get_despacho($id_despacho_mineral) === null) {
            return ApiResponse::error('Despacho no encontrado', 404);
        }

        $error = self::validar_liquidacion($payload);
        if ($error !== null) {
            return ApiResponse::error($error);
        }

        $detallesNormalizados = self::normalizar_detalles((array) $payload['detalles']);
        $importes = self::calcular_importes($payload, $detallesNormalizados);

        $idLiquidacion = DB::transaction(function () use ($id_despacho_mineral, $payload, $id_empleado, $importes, $detallesNormalizados) {
            $id = VentaMineralAnalisisLiquidacionData::registrar_liquidacion([
                'id_despacho_mineral' => $id_despacho_mineral,
                'id_cliente' => (int) $payload['id_cliente'],
                'id_empleado_registro' => $id_empleado,
                'codigo_liquidacion' => (string) $payload['codigo_liquidacion'],
                'fecha_liquidacion' => (string) $payload['fecha_liquidacion'],
                'fecha_fijacion' => $payload['fecha_fijacion'] ?? null,
                'porcentaje_igv' => $importes['porcentaje_igv'],
                'porcentaje_detraccion' => $importes['porcentaje_detraccion'],
                'peso_humedo' => $importes['peso_humedo'],
                'porcentaje_humedad' => $importes['porcentaje_humedad'],
                'peso_seco' => $importes['peso_seco'],
                'merma' => $importes['merma'],
                'peso_seco_neto' => $importes['peso_seco_neto'],
                'total_pagables' => $importes['total_pagables'],
                'total_deducciones' => $importes['total_deducciones'],
                'valor_por_tonelada' => $importes['valor_por_tonelada'],
                'subtotal' => $importes['subtotal'],
                'igv' => $importes['igv'],
                'total' => $importes['total'],
                'detraccion' => $importes['detraccion'],
                'neto' => $importes['neto'],
                'observaciones' => $payload['observaciones'] ?? null,
            ]);

            VentaMineralAnalisisLiquidacionData::reemplazar_detalles_liquidacion($id, $detallesNormalizados);

            return $id;
        });

        VentaMineralData::recalcular_estado_despacho($id_despacho_mineral);

        $liquidacion = VentaMineralAnalisisLiquidacionData::get_liquidacion($idLiquidacion);

        return ApiResponse::success($liquidacion, 'Liquidacion registrada correctamente');
    }

    /**
     * Edita una liquidacion de mineral y sus elementos.
     *
     * Si ya tiene un comprobante sin pagos, el comprobante se recalcula con
     * los nuevos importes.
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_liquidacion(int $id_liquidacion_mineral, array $payload): array
    {
        $liquidacion = VentaMineralAnalisisLiquidacionData::get_liquidacion($id_liquidacion_mineral);

        if ($liquidacion === null) {
            return ApiResponse::error('Liquidacion no encontrada', 404);
        }

        $error = self::validar_liquidacion($payload);
        if ($error !== null) {
            return ApiResponse::error($error);
        }

        $comprobante = VentaMineralAnalisisLiquidacionData::get_comprobante_de_liquidacion($id_liquidacion_mineral);

        if ($comprobante !== null
            && VentaMineralComprobanteData::contar_pagos('liquidacion', (int) $comprobante->id) > 0
        ) {
            return ApiResponse::error(
                'No se puede editar la liquidacion: su comprobante ya tiene pagos registrados.',
                409
            );
        }

        $detallesNormalizados = self::normalizar_detalles((array) $payload['detalles']);
        $importes = self::calcular_importes($payload, $detallesNormalizados);

        DB::transaction(function () use ($id_liquidacion_mineral, $payload, $importes, $detallesNormalizados) {
            VentaMineralAnalisisLiquidacionData::actualizar_liquidacion([
                'id_liquidacion_mineral' => $id_liquidacion_mineral,
                'id_cliente' => (int) $payload['id_cliente'],
                'codigo_liquidacion' => (string) $payload['codigo_liquidacion'],
                'fecha_liquidacion' => (string) $payload['fecha_liquidacion'],
                'fecha_fijacion' => $payload['fecha_fijacion'] ?? null,
                'porcentaje_igv' => $importes['porcentaje_igv'],
                'porcentaje_detraccion' => $importes['porcentaje_detraccion'],
                'peso_humedo' => $importes['peso_humedo'],
                'porcentaje_humedad' => $importes['porcentaje_humedad'],
                'peso_seco' => $importes['peso_seco'],
                'merma' => $importes['merma'],
                'peso_seco_neto' => $importes['peso_seco_neto'],
                'total_pagables' => $importes['total_pagables'],
                'total_deducciones' => $importes['total_deducciones'],
                'valor_por_tonelada' => $importes['valor_por_tonelada'],
                'subtotal' => $importes['subtotal'],
                'igv' => $importes['igv'],
                'total' => $importes['total'],
                'detraccion' => $importes['detraccion'],
                'neto' => $importes['neto'],
                'observaciones' => $payload['observaciones'] ?? null,
            ]);

            VentaMineralAnalisisLiquidacionData::reemplazar_detalles_liquidacion(
                $id_liquidacion_mineral,
                $detallesNormalizados
            );
        });

        if ($comprobante !== null) {
            self::recalcular_comprobante_liquidacion((int) $comprobante->id);
        }

        VentaMineralData::recalcular_estado_despacho((int) $liquidacion->id_despacho_mineral);

        $actualizada = VentaMineralAnalisisLiquidacionData::get_liquidacion($id_liquidacion_mineral);

        return ApiResponse::success($actualizada, 'Liquidacion actualizada correctamente');
    }

    /**
     * Elimina una liquidacion de mineral.
     */
    public static function eliminar_liquidacion(int $id_liquidacion_mineral): array
    {
        $liquidacion = VentaMineralAnalisisLiquidacionData::get_liquidacion($id_liquidacion_mineral);

        if ($liquidacion === null) {
            return ApiResponse::error('Liquidacion no encontrada', 404);
        }

        $comprobante = VentaMineralAnalisisLiquidacionData::get_comprobante_de_liquidacion($id_liquidacion_mineral);

        if ($comprobante !== null) {
            if (VentaMineralComprobanteData::contar_pagos('liquidacion', (int) $comprobante->id) > 0) {
                return ApiResponse::error(
                    'No se puede eliminar la liquidacion: su comprobante ya tiene pagos registrados.',
                    409
                );
            }

            VentaMineralComprobanteData::eliminar_comprobante('liquidacion', (int) $comprobante->id);
        }

        VentaMineralAnalisisLiquidacionData::eliminar_liquidacion($id_liquidacion_mineral);
        VentaMineralData::recalcular_estado_despacho((int) $liquidacion->id_despacho_mineral);

        return ApiResponse::success(null, 'Liquidacion eliminada correctamente');
    }

    /**
     * Recalcula los importes de un comprobante de analisis a partir de los
     * analisis que factura (desglosando IGV desde el total).
     */
    public static function recalcular_comprobante_analisis(int $id_comprobante): void
    {
        $comprobante = VentaMineralComprobanteData::get_comprobante('analisis', $id_comprobante);

        if ($comprobante === null) {
            return;
        }

        $analisis = VentaMineralAnalisisLiquidacionData::get_analisis_por_comprobante([$id_comprobante]);
        $ids = array_map(fn ($a) => (int) $a->id_analisis_laboratorio, $analisis[$id_comprobante] ?? []);
        $totalBruto = VentaMineralAnalisisLiquidacionData::sumar_costo_analisis($ids);
        $esAutodetraible = !empty($comprobante->es_autodetraible);

        $importes = CalculosDespacho::calcular_importes_desde_total(
            total: $totalBruto,
            porcentajeIgv: (float) $comprobante->porcentaje_igv,
            porcentajeDetraccion: $comprobante->con_detraccion
                ? (float) $comprobante->porcentaje_detraccion
                : 0.0,
            esAutodetraible: $esAutodetraible,
            detraccionEntera: true,
        );

        VentaMineralComprobanteData::actualizar_comprobante('analisis', [
            'id_comprobante' => $id_comprobante,
            'codigo_comprobante' => (string) $comprobante->codigo_comprobante,
            'fecha_emision' => (string) $comprobante->fecha_emision,
            'con_detraccion' => $comprobante->con_detraccion,
            'es_autodetraible' => $esAutodetraible,
            'porcentaje_detraccion' => (float) $comprobante->porcentaje_detraccion,
            'porcentaje_igv' => (float) $comprobante->porcentaje_igv,
            'subtotal' => $importes['subtotal'],
            'igv' => $importes['igv'],
            'total' => $importes['total'],
            'monto_detraccion' => $importes['monto_detraccion'],
            'neto_a_pagar' => $importes['neto_a_pagar'],
        ]);
    }

    /**
     * Recalcula los importes de un comprobante de liquidacion a partir de la
     * liquidacion que lo respalda.
     */
    public static function recalcular_comprobante_liquidacion(int $id_comprobante): void
    {
        $comprobante = VentaMineralComprobanteData::get_comprobante('liquidacion', $id_comprobante);

        if ($comprobante === null || $comprobante->id_liquidacion_mineral === null) {
            return;
        }

        $liquidacion = VentaMineralAnalisisLiquidacionData::get_liquidacion((int) $comprobante->id_liquidacion_mineral);

        if ($liquidacion === null) {
            return;
        }

        $esAutodetraible = !empty($comprobante->es_autodetraible);

        $importes = CalculosDespacho::calcular_importes(
            subtotal: (float) $liquidacion->subtotal,
            porcentajeIgv: (float) $liquidacion->porcentaje_igv,
            porcentajeDetraccion: $comprobante->con_detraccion
                ? (float) $liquidacion->porcentaje_detraccion
                : 0.0,
            esAutodetraible: $esAutodetraible,
            detraccionEntera: false,
        );

        VentaMineralComprobanteData::actualizar_comprobante('liquidacion', [
            'id_comprobante' => $id_comprobante,
            'codigo_comprobante' => (string) $comprobante->codigo_comprobante,
            'fecha_emision' => (string) $comprobante->fecha_emision,
            'tipo_cambio' => (float) ($comprobante->tipo_cambio ?? 1),
            'con_detraccion' => $comprobante->con_detraccion,
            'es_autodetraible' => $esAutodetraible,
            'porcentaje_detraccion' => (float) $liquidacion->porcentaje_detraccion,
            'porcentaje_igv' => (float) $liquidacion->porcentaje_igv,
            'subtotal' => $importes['subtotal'],
            'igv' => $importes['igv'],
            'total' => $importes['total'],
            'monto_detraccion' => $importes['monto_detraccion'],
            'monto_detraccion_soles' => CalculosDespacho::monto_detraccion_soles(
                $importes['monto_detraccion'],
                (float) ($comprobante->tipo_cambio ?? 1)
            ),
            'neto_a_pagar' => $importes['neto_a_pagar'],
            'id_liquidacion_mineral' => (int) $liquidacion->id_liquidacion_mineral,
        ]);
    }

    /**
     * Normaliza los detalles de elementos quimicos de una liquidacion.
     *
     * @param array<int, mixed> $detalles
     * @return array<int, array<string, mixed>>
     */
    private static function normalizar_detalles(array $detalles): array
    {
        $resultado = [];
        foreach ($detalles as $fila) {
            $item = (array) $fila;
            $ley = (float) ($item['ley_elemento'] ?? 0);
            $unidadMedida = isset($item['unidad_medida']) && $item['unidad_medida'] !== ''
                ? (string) $item['unidad_medida']
                : null;
            $precio = (float) ($item['precio'] ?? 0);
            $unidadPrecio = isset($item['unidad_medida_precio']) && $item['unidad_medida_precio'] !== ''
                ? (string) $item['unidad_medida_precio']
                : null;
            $pagable = CalculosDespacho::round2((float) ($item['pagable'] ?? 0));

            $resultado[] = [
                'elemento_quimico' => (string) $item['elemento_quimico'],
                'ley_elemento' => $ley,
                'unidad_medida' => $unidadMedida,
                'precio' => $precio,
                'unidad_medida_precio' => $unidadPrecio,
                'pagable' => $pagable,
            ];
        }

        return $resultado;
    }

    /**
     * Calcula los importes de una liquidacion de mineral.
     *
     * peso_seco (TMS)       = peso_humedo * (1 - %humedad/100)  [o editable]
     * peso_seco_neto (TMSN) = peso_seco * (1 - %merma/100)      [o editable]
     * total_pagables        = suma(detalles.pagable)
     * valor_por_tonelada    = total_pagables - total_deducciones
     * subtotal              = valor_por_tonelada * peso_seco_neto
     * igv                   = subtotal * %igv / 100
     * total                 = subtotal + igv
     * detraccion            = total * %detraccion / 100 (2 decimales en USD)
     * neto                  = total - detraccion
     *
     * @param array<string, mixed> $payload
     * @param array<int, array<string, mixed>> $detalles
     * @return array<string, mixed>
     */
    private static function calcular_importes(array $payload, array $detalles): array
    {
        $pesoHumedo = (float) ($payload['peso_humedo'] ?? 0);
        $porcentajeHumedad = (float) ($payload['porcentaje_humedad'] ?? 0);
        $merma = $payload['merma'] !== null
            ? (float) $payload['merma']
            : CalculosDespacho::MERMA_POR_DEFECTO;

        $pesoSecoCalculado = CalculosDespacho::round3(
            max(0.0, $pesoHumedo * (1.0 - ($porcentajeHumedad / 100.0)))
        );
        $pesoSeco = $payload['peso_seco'] !== null
            ? CalculosDespacho::round3(max(0.0, (float) $payload['peso_seco']))
            : $pesoSecoCalculado;

        $pesoSecoNetoCalculado = CalculosDespacho::round3(
            max(0.0, $pesoSeco * (1.0 - ($merma / 100.0)))
        );
        $pesoSecoNeto = ($payload['peso_seco_neto'] ?? null) !== null
            ? CalculosDespacho::round3(max(0.0, (float) $payload['peso_seco_neto']))
            : $pesoSecoNetoCalculado;

        $totalPagablesCalculado = array_reduce($detalles, fn (float $acc, array $d) => $acc + (float) $d['pagable'], 0.0);
        $totalPagablesExacto = ($payload['total_pagables'] ?? null) !== null
            ? max(0.0, (float) $payload['total_pagables'])
            : $totalPagablesCalculado;
        $totalDeduccionesExacto = max(0.0, (float) ($payload['total_deducciones'] ?? 0));
        $valorPorToneladaExacto = max(0.0, $totalPagablesExacto - $totalDeduccionesExacto);

        $subtotalExacto = $valorPorToneladaExacto * $pesoSecoNeto;

        $porcentajeIgv = $payload['porcentaje_igv'] !== null && $payload['porcentaje_igv'] !== ''
            ? (float) $payload['porcentaje_igv']
            : CalculosDespacho::IGV_POR_DEFECTO;
        $porcentajeDetraccion = $payload['porcentaje_detraccion'] !== null && $payload['porcentaje_detraccion'] !== ''
            ? (float) $payload['porcentaje_detraccion']
            : CalculosDespacho::DETRACCION_ESTANDAR_POR_DEFECTO;

        $importes = CalculosDespacho::calcular_importes(
            subtotal: $subtotalExacto,
            porcentajeIgv: $porcentajeIgv,
            porcentajeDetraccion: $porcentajeDetraccion,
            esAutodetraible: false,
            detraccionEntera: false,
        );

        return [
            'peso_humedo' => $pesoHumedo,
            'porcentaje_humedad' => $porcentajeHumedad,
            'peso_seco' => $pesoSeco,
            'merma' => $merma,
            'peso_seco_neto' => $pesoSecoNeto,
            'total_pagables' => CalculosDespacho::round2($totalPagablesExacto),
            'total_deducciones' => CalculosDespacho::round2($totalDeduccionesExacto),
            'valor_por_tonelada' => CalculosDespacho::round2($valorPorToneladaExacto),
            'porcentaje_igv' => $porcentajeIgv,
            'porcentaje_detraccion' => $porcentajeDetraccion,
            'subtotal' => $importes['subtotal'],
            'igv' => $importes['igv'],
            'total' => $importes['total'],
            'detraccion' => $importes['monto_detraccion'],
            'neto' => $importes['neto_a_pagar'],
        ];
    }

    /**
     * Codigo del cliente del analisis.
     *
     * @param array<string, mixed> $payload
     */
    private static function resolver_codigo_cliente(array $payload, object $despacho): ?string
    {
        $asumidoPor = (string) ($payload['asumido_por'] ?? AsumidoPorAnalisis::Propio->value);

        if ($asumidoPor === AsumidoPorAnalisis::Cliente->value) {
            $codigo = trim((string) ($payload['codigo_cliente'] ?? ''));

            return $codigo === '' ? null : $codigo;
        }

        $labor = trim((string) ($despacho->labor ?? ''));

        if ($labor === '') {
            return null;
        }

        return CalculosDespacho::codigo_cliente_analisis_propio(
            $labor,
            (int) round((float) $despacho->cantidad_sacos)
        );
    }

    /**
     * Valida los datos de un analisis.
     *
     * @param array<string, mixed> $payload
     */
    private static function validar_analisis(array $payload, object $despacho): ?string
    {
        $asumidoPor = (string) ($payload['asumido_por'] ?? '');
        if (!in_array($asumidoPor, AsumidoPorAnalisis::valores(), true)) {
            return 'Debe indicar si el analisis lo asume la empresa o el cliente';
        }

        $idLaboratorio = (int) ($payload['id_laboratorio'] ?? 0);
        if ($idLaboratorio <= 0) {
            return 'Debe seleccionar el laboratorio';
        }

        if (VentaMineralCatalogoService::get_laboratorio($idLaboratorio) === null) {
            return 'El laboratorio seleccionado no existe';
        }

        if ($asumidoPor === AsumidoPorAnalisis::Cliente->value) {
            if (trim((string) ($payload['codigo_cliente'] ?? '')) === '') {
                return 'Debe indicar el codigo del cliente del analisis';
            }

            if ((int) ($payload['id_cliente'] ?? 0) <= 0) {
                return 'Debe seleccionar el cliente que asume el analisis';
            }
        }

        if ((float) ($payload['costo_servicio'] ?? 0) < 0) {
            return 'El costo del servicio no puede ser negativo';
        }

        $humedad = (float) ($payload['porcentaje_humedad'] ?? 0);
        if ($humedad < 0 || $humedad > 100) {
            return 'El porcentaje de humedad debe estar entre 0 y 100';
        }

        return null;
    }

    /**
     * Valida los datos de una liquidacion y sus elementos.
     *
     * @param array<string, mixed> $payload
     */
    private static function validar_liquidacion(array $payload): ?string
    {
        if (trim((string) ($payload['codigo_liquidacion'] ?? '')) === '') {
            return 'Debe indicar el codigo de la liquidacion';
        }

        if ((int) ($payload['id_cliente'] ?? 0) <= 0) {
            return 'Debe seleccionar el cliente de la liquidacion';
        }

        if (empty($payload['fecha_liquidacion'])) {
            return 'Debe indicar la fecha de la liquidacion';
        }

        if ((float) ($payload['peso_humedo'] ?? 0) <= 0) {
            return 'El peso humedo debe ser mayor a 0';
        }

        $porcentajeHumedad = (float) ($payload['porcentaje_humedad'] ?? 0);
        if ($porcentajeHumedad < 0 || $porcentajeHumedad > 100) {
            return 'El porcentaje de humedad debe estar entre 0 y 100';
        }

        if ($payload['merma'] !== null) {
            $merma = (float) $payload['merma'];
            if ($merma < 0 || $merma > 100) {
                return 'El porcentaje de merma debe estar entre 0 y 100';
            }
        }

        $porcentajeIgv = (float) ($payload['porcentaje_igv'] ?? CalculosDespacho::IGV_POR_DEFECTO);
        if ($porcentajeIgv < 0 || $porcentajeIgv > 100) {
            return 'El porcentaje de IGV debe estar entre 0 y 100';
        }

        $porcentajeDetraccion = (float) ($payload['porcentaje_detraccion'] ?? 0);
        if ($porcentajeDetraccion < 0 || $porcentajeDetraccion > 100) {
            return 'El porcentaje de detraccion debe estar entre 0 y 100';
        }

        $detalles = (array) ($payload['detalles'] ?? []);
        if (empty($detalles)) {
            return 'Debe agregar al menos un elemento a la liquidacion';
        }

        foreach ($detalles as $idx => $fila) {
            $item = (array) $fila;
            $elemento = (string) ($item['elemento_quimico'] ?? '');
            if (!in_array($elemento, ElementoQuimicoMineral::valores(), true)) {
                return 'Elemento quimico no valido en la fila #' . ($idx + 1);
            }

            if (!empty($item['unidad_medida'])
                && !in_array((string) $item['unidad_medida'], UnidadMedidaLeyMineral::valores(), true)
            ) {
                return 'Unidad de medida de ley no valida en la fila #' . ($idx + 1);
            }

            if (!empty($item['unidad_medida_precio'])
                && !in_array((string) $item['unidad_medida_precio'], UnidadMedidaPrecioMineral::valores(), true)
            ) {
                return 'Unidad de medida de precio no valida en la fila #' . ($idx + 1);
            }

            if ((float) ($item['pagable'] ?? -1) < 0) {
                return 'El valor pagable no puede ser negativo en la fila #' . ($idx + 1);
            }
        }

        return null;
    }
}
