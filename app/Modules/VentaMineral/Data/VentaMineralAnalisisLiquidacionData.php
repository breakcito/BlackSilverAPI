<?php

namespace App\Modules\VentaMineral\Data;

use App\Models\AnalisisLaboratorio;
use App\Models\DetalleLiquidacionMineral;
use App\Models\LiquidacionMineral;
use App\Shared\Enums\VentaMineral\EstadoLiquidacionMineral;
use Illuminate\Support\Facades\DB;

/**
 * Data de los analisis de laboratorio y de las liquidaciones de mineral.
 *
 * Es el unico lugar con SQL de esa parte del arbol.
 */
class VentaMineralAnalisisLiquidacionData
{
    /**
     * Analisis de un despacho.
     */
    public static function get_analisis(int $id_despacho_mineral): array
    {
        $sql = '
        SELECT
            a.id AS id_analisis_laboratorio,
            a.id_lote_mineral,
            a.id_despacho_mineral,
            a.id_comprobante_analisis_despacho,
            a.id_pago_comprobante_analisis_despacho,
            a.id_laboratorio,
            a.id_cliente,
            a.id_empleado_registro,
            a.asumido_por,
            a.codigo_laboratorio,
            a.codigo_cliente,
            a.fecha_analisis,
            a.evidencias,
            a.porcentaje_humedad,
            a.ley_oro,
            a.ley_plata,
            a.ley_cobre,
            a.ley_zinc,
            a.ley_arsenico,
            a.ley_hierro,
            a.ley_plomo,
            a.costo_servicio,
            a.created_at,
            lab.razon_social AS laboratorio,
            lab.ruc AS laboratorio_ruc,
            cli.razon_social AS cliente,
            CONCAT(e.nombre, " ", COALESCE(e.apellido, "")) AS empleado_registro,
            pa.medio_pago AS pago_directo_medio_pago,
            pa.numero_operacion AS pago_directo_numero_operacion,
            pa.fecha_hora_pago AS pago_directo_fecha_hora_pago,
            pa.monto_pagado AS pago_directo_monto_pagado,
            pa.observacion AS pago_directo_observacion
        FROM analisis_laboratorio a
        LEFT JOIN laboratorio lab ON lab.id = a.id_laboratorio
        LEFT JOIN cliente cli ON cli.id = a.id_cliente
        LEFT JOIN empleado e ON e.id = a.id_empleado_registro
        LEFT JOIN pago_comprobante_analisis_despacho pa ON pa.id = a.id_pago_comprobante_analisis_despacho
        WHERE a.id_despacho_mineral = :id_despacho_mineral
        ORDER BY a.id ASC
        ';

        $rows = DB::select($sql, ['id_despacho_mineral' => $id_despacho_mineral]);

        foreach ($rows as $row) {
            $row->id_analisis_laboratorio = (int) $row->id_analisis_laboratorio;
            $row->id_comprobante_analisis_despacho = $row->id_comprobante_analisis_despacho !== null
                ? (int) $row->id_comprobante_analisis_despacho
                : null;
            $row->id_pago_comprobante_analisis_despacho = $row->id_pago_comprobante_analisis_despacho !== null
                ? (int) $row->id_pago_comprobante_analisis_despacho
                : null;
            $row->id_laboratorio = $row->id_laboratorio !== null ? (int) $row->id_laboratorio : null;
            $row->ley_hierro = (float) ($row->ley_hierro ?? 0);
            $row->ley_plomo = (float) ($row->ley_plomo ?? 0);
            $row->pago_directo_monto_pagado = $row->pago_directo_monto_pagado !== null
                ? (float) $row->pago_directo_monto_pagado
                : null;
            $row->evidencias = VentaMineralData::decode_json($row->evidencias ?? null);
        }

        return $rows;
    }

    /**
     * Un analisis de laboratorio.
     */
    public static function get_analisis_by_id(int $id_analisis_laboratorio): ?object
    {
        $row = DB::table('analisis_laboratorio')
            ->where('id', $id_analisis_laboratorio)
            ->first();

        if ($row === null) {
            return null;
        }

        $row->id_analisis_laboratorio = (int) $row->id;
        $row->id_comprobante_analisis_despacho = $row->id_comprobante_analisis_despacho !== null
            ? (int) $row->id_comprobante_analisis_despacho
            : null;
        $row->id_pago_comprobante_analisis_despacho = $row->id_pago_comprobante_analisis_despacho !== null
            ? (int) $row->id_pago_comprobante_analisis_despacho
            : null;
        $row->ley_hierro = (float) ($row->ley_hierro ?? 0);
        $row->ley_plomo = (float) ($row->ley_plomo ?? 0);
        $row->evidencias = VentaMineralData::decode_json($row->evidencias ?? null);

        return $row;
    }

    /**
     * Registra un analisis de laboratorio.
     *
     * @param array<string, mixed> $d
     */
    public static function registrar_analisis(array $d): int
    {
        return AnalisisLaboratorio::insertGetId([
            'id_lote_mineral' => isset($d['id_lote_mineral']) && (int) $d['id_lote_mineral'] > 0
                ? (int) $d['id_lote_mineral']
                : null,
            'id_despacho_mineral' => (int) $d['id_despacho_mineral'],
            'id_comprobante_analisis_despacho' => null,
            'id_pago_comprobante_analisis_despacho' => null,
            'id_laboratorio' => isset($d['id_laboratorio']) && (int) $d['id_laboratorio'] > 0
                ? (int) $d['id_laboratorio']
                : null,
            'id_cliente' => isset($d['id_cliente']) && (int) $d['id_cliente'] > 0
                ? (int) $d['id_cliente']
                : null,
            'id_empleado_registro' => (int) $d['id_empleado_registro'],
            'asumido_por' => (string) $d['asumido_por'],
            'codigo_laboratorio' => isset($d['codigo_laboratorio']) && $d['codigo_laboratorio'] !== ''
                ? (string) $d['codigo_laboratorio']
                : null,
            'codigo_cliente' => isset($d['codigo_cliente']) && $d['codigo_cliente'] !== ''
                ? (string) $d['codigo_cliente']
                : null,
            'fecha_analisis' => isset($d['fecha_analisis']) && $d['fecha_analisis'] !== ''
                ? (string) $d['fecha_analisis']
                : null,
            'evidencias' => VentaMineralData::encode_json($d['evidencias'] ?? null),
            'porcentaje_humedad' => (float) ($d['porcentaje_humedad'] ?? 0),
            'ley_oro' => (float) ($d['ley_oro'] ?? 0),
            'ley_plata' => (float) ($d['ley_plata'] ?? 0),
            'ley_cobre' => (float) ($d['ley_cobre'] ?? 0),
            'ley_zinc' => (float) ($d['ley_zinc'] ?? 0),
            'ley_arsenico' => (float) ($d['ley_arsenico'] ?? 0),
            'ley_hierro' => (float) ($d['ley_hierro'] ?? 0),
            'ley_plomo' => (float) ($d['ley_plomo'] ?? 0),
            'costo_servicio' => round((float) ($d['costo_servicio'] ?? 0), 2),
            'created_at' => now()->toDateTimeString(),
        ]);
    }

    /**
     * Actualiza un analisis de laboratorio.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_analisis(array $d): void
    {
        $actualizaciones = [
            'id_laboratorio' => isset($d['id_laboratorio']) && (int) $d['id_laboratorio'] > 0
                ? (int) $d['id_laboratorio']
                : null,
            'id_cliente' => isset($d['id_cliente']) && (int) $d['id_cliente'] > 0
                ? (int) $d['id_cliente']
                : null,
            'asumido_por' => (string) $d['asumido_por'],
            'codigo_laboratorio' => isset($d['codigo_laboratorio']) && $d['codigo_laboratorio'] !== ''
                ? (string) $d['codigo_laboratorio']
                : null,
            'codigo_cliente' => isset($d['codigo_cliente']) && $d['codigo_cliente'] !== ''
                ? (string) $d['codigo_cliente']
                : null,
            'fecha_analisis' => isset($d['fecha_analisis']) && $d['fecha_analisis'] !== ''
                ? (string) $d['fecha_analisis']
                : null,
            'porcentaje_humedad' => (float) ($d['porcentaje_humedad'] ?? 0),
            'ley_oro' => (float) ($d['ley_oro'] ?? 0),
            'ley_plata' => (float) ($d['ley_plata'] ?? 0),
            'ley_cobre' => (float) ($d['ley_cobre'] ?? 0),
            'ley_zinc' => (float) ($d['ley_zinc'] ?? 0),
            'ley_arsenico' => (float) ($d['ley_arsenico'] ?? 0),
            'ley_hierro' => (float) ($d['ley_hierro'] ?? 0),
            'ley_plomo' => (float) ($d['ley_plomo'] ?? 0),
            'costo_servicio' => round((float) ($d['costo_servicio'] ?? 0), 2),
        ];

        if (array_key_exists('evidencias', $d)) {
            $actualizaciones['evidencias'] = VentaMineralData::encode_json($d['evidencias'] ?? null);
        }

        DB::table('analisis_laboratorio')
            ->where('id', (int) $d['id_analisis_laboratorio'])
            ->update($actualizaciones);
    }

    /**
     * Elimina un analisis de laboratorio.
     */
    public static function eliminar_analisis(int $id_analisis_laboratorio): void
    {
        DB::table('analisis_laboratorio')
            ->where('id', $id_analisis_laboratorio)
            ->delete();
    }

    /**
     * Registra un pago directo sobre uno o varios analisis de laboratorio (sin factura).
     *
     * @param array<int, int> $ids_analisis
     * @param array<string, mixed> $d
     */
    public static function registrar_pago_directo_analisis(array $ids_analisis, array $d): int
    {
        return DB::transaction(function () use ($ids_analisis, $d) {
            $idPago = DB::table('pago_comprobante_analisis_despacho')->insertGetId([
                'id_comprobante_analisis_despacho' => null,
                'id_cuenta_bancaria_empresa' => isset($d['id_cuenta_bancaria_empresa'])
                    && (int) $d['id_cuenta_bancaria_empresa'] > 0
                        ? (int) $d['id_cuenta_bancaria_empresa']
                        : null,
                'id_empleado_registro' => (int) $d['id_empleado_registro'],
                'medio_pago' => (string) $d['medio_pago'],
                'numero_operacion' => isset($d['numero_operacion']) && $d['numero_operacion'] !== ''
                    ? (string) $d['numero_operacion']
                    : null,
                'fecha_hora_pago' => (string) $d['fecha_hora_pago'],
                'es_para_detraccion' => 0,
                'es_pago_directo' => 1,
                'observacion' => isset($d['observacion']) && $d['observacion'] !== ''
                    ? (string) $d['observacion']
                    : null,
                'evidencias' => VentaMineralData::encode_json($d['evidencias'] ?? null),
                'monto_pagado' => round((float) $d['monto_pagado'], 2),
                'created_at' => now()->toDateTimeString(),
            ]);

            DB::table('analisis_laboratorio')
                ->whereIn('id', $ids_analisis)
                ->update(['id_pago_comprobante_analisis_despacho' => $idPago]);

            return $idPago;
        });
    }

    /**
     * Asigna un conjunto de analisis a un comprobante de analisis.
     *
     * @param array<int, mixed> $ids_analisis
     */
    public static function asignar_analisis_comprobante(array $ids_analisis, int $id_comprobante): void
    {
        if (empty($ids_analisis)) {
            return;
        }

        DB::table('analisis_laboratorio')
            ->whereIn('id', $ids_analisis)
            ->update(['id_comprobante_analisis_despacho' => $id_comprobante]);
    }

    /**
     * Desasigna un analisis de su comprobante.
     */
    public static function desasignar_analisis(int $id_analisis_laboratorio): void
    {
        DB::table('analisis_laboratorio')
            ->where('id', $id_analisis_laboratorio)
            ->update(['id_comprobante_analisis_despacho' => null]);
    }

    /**
     * Analisis asociados a cada comprobante de analisis.
     *
     * @param array<int, mixed> $ids_comprobantes
     * @return array<int, array<object>>
     */
    public static function get_analisis_por_comprobante(array $ids_comprobantes): array
    {
        if (empty($ids_comprobantes)) {
            return [];
        }

        $rows = DB::table('analisis_laboratorio')
            ->whereIn('id_comprobante_analisis_despacho', $ids_comprobantes)
            ->orderBy('id', 'asc')
            ->get();

        $resultado = [];
        foreach ($rows as $row) {
            $row->id_analisis_laboratorio = (int) $row->id;
            $row->id_comprobante_analisis_despacho = $row->id_comprobante_analisis_despacho !== null
                ? (int) $row->id_comprobante_analisis_despacho
                : null;
            $row->id_pago_comprobante_analisis_despacho = $row->id_pago_comprobante_analisis_despacho !== null
                ? (int) $row->id_pago_comprobante_analisis_despacho
                : null;
            $row->id_laboratorio = $row->id_laboratorio !== null ? (int) $row->id_laboratorio : null;
            $row->id_cliente = $row->id_cliente !== null ? (int) $row->id_cliente : null;
            $row->porcentaje_humedad = (float) ($row->porcentaje_humedad ?? 0);
            $row->ley_oro = (float) ($row->ley_oro ?? 0);
            $row->ley_plata = (float) ($row->ley_plata ?? 0);
            $row->ley_cobre = (float) ($row->ley_cobre ?? 0);
            $row->ley_zinc = (float) ($row->ley_zinc ?? 0);
            $row->ley_arsenico = (float) ($row->ley_arsenico ?? 0);
            $row->ley_hierro = (float) ($row->ley_hierro ?? 0);
            $row->ley_plomo = (float) ($row->ley_plomo ?? 0);
            $row->costo_servicio = (float) ($row->costo_servicio ?? 0);
            $row->evidencias = VentaMineralData::decode_json($row->evidencias ?? null);

            $resultado[(int) $row->id_comprobante_analisis_despacho][] = $row;
        }

        return $resultado;
    }

    /**
     * Suma del costo de servicio de un conjunto de analisis.
     *
     * @param array<int, mixed> $ids_analisis
     */
    public static function sumar_costo_analisis(array $ids_analisis): float
    {
        if (empty($ids_analisis)) {
            return 0.0;
        }

        $total = (float) DB::table('analisis_laboratorio')
            ->whereIn('id', $ids_analisis)
            ->sum('costo_servicio');

        return round($total, 2);
    }

    /**
     * Liquidaciones de un despacho con sus detalles de elementos.
     */
    public static function get_liquidaciones(int $id_despacho_mineral): array
    {
        $sql = '
        SELECT
            li.id AS id_liquidacion_mineral,
            li.id_despacho_mineral,
            li.id_cliente,
            li.id_empleado_registro,
            li.codigo_liquidacion,
            li.fecha_liquidacion,
            li.fecha_fijacion,
            li.porcentaje_igv,
            li.porcentaje_detraccion,
            li.peso_humedo,
            li.porcentaje_humedad,
            li.peso_seco,
            li.merma,
            li.peso_seco_neto,
            li.total_pagables,
            li.total_deducciones,
            li.valor_por_tonelada,
            li.subtotal,
            li.igv,
            li.total,
            li.detraccion,
            li.neto,
            li.observaciones,
            li.created_at,
            li.estado,
            cli.razon_social AS cliente,
            CONCAT(e.nombre, " ", COALESCE(e.apellido, "")) AS empleado_registro
        FROM liquidacion_mineral li
        LEFT JOIN cliente cli ON cli.id = li.id_cliente
        LEFT JOIN empleado e ON e.id = li.id_empleado_registro
        WHERE li.id_despacho_mineral = :id_despacho_mineral
        ORDER BY li.id ASC
        ';

        $rows = DB::select($sql, ['id_despacho_mineral' => $id_despacho_mineral]);
        $ids = array_map(fn ($r) => (int) $r->id_liquidacion_mineral, $rows);
        $detallesPorLiq = self::get_detalles_por_liquidacion($ids);

        foreach ($rows as $row) {
            self::normalizar_liquidacion($row);
            $row->detalles = $detallesPorLiq[$row->id_liquidacion_mineral] ?? [];
        }

        return $rows;
    }

    /**
     * Una liquidacion de mineral con sus detalles.
     */
    public static function get_liquidacion(int $id_liquidacion_mineral): ?object
    {
        $row = DB::table('liquidacion_mineral')
            ->where('id', $id_liquidacion_mineral)
            ->first();

        if ($row === null) {
            return null;
        }

        $row->id_liquidacion_mineral = (int) $row->id;
        self::normalizar_liquidacion($row);
        $detalles = self::get_detalles_por_liquidacion([$row->id_liquidacion_mineral]);
        $row->detalles = $detalles[$row->id_liquidacion_mineral] ?? [];

        return $row;
    }

    /**
     * Normaliza los tipos numericos de una liquidacion.
     */
    private static function normalizar_liquidacion(object $row): void
    {
        $row->id_liquidacion_mineral = (int) $row->id_liquidacion_mineral;
        $row->id_cliente = $row->id_cliente !== null ? (int) $row->id_cliente : null;
        $row->porcentaje_igv = (float) ($row->porcentaje_igv ?? 0);
        $row->porcentaje_detraccion = (float) ($row->porcentaje_detraccion ?? 0);
        $row->peso_humedo = (float) ($row->peso_humedo ?? 0);
        $row->porcentaje_humedad = (float) ($row->porcentaje_humedad ?? 0);
        $row->peso_seco = (float) ($row->peso_seco ?? 0);
        $row->merma = (float) ($row->merma ?? 0);
        $row->peso_seco_neto = (float) ($row->peso_seco_neto ?? 0);
        $row->total_pagables = (float) ($row->total_pagables ?? 0);
        $row->total_deducciones = (float) ($row->total_deducciones ?? 0);
        $row->valor_por_tonelada = (float) ($row->valor_por_tonelada ?? 0);
        $row->subtotal = (float) ($row->subtotal ?? 0);
        $row->igv = (float) ($row->igv ?? 0);
        $row->total = (float) ($row->total ?? 0);
        $row->detraccion = (float) ($row->detraccion ?? 0);
        $row->neto = (float) ($row->neto ?? 0);
        $row->estado = $row->estado ?? EstadoLiquidacionMineral::Borrador->value;
    }

    /**
     * Detalles de elementos quimicos agrupados por liquidacion.
     *
     * @param array<int, int> $ids_liquidaciones
     * @return array<int, array<int, object>>
     */
    public static function get_detalles_por_liquidacion(array $ids_liquidaciones): array
    {
        if (empty($ids_liquidaciones)) {
            return [];
        }

        $rows = DB::table('detalle_liquidacion_mineral')
            ->whereIn('id_liquidacion_mineral', $ids_liquidaciones)
            ->orderBy('id', 'asc')
            ->get();

        $resultado = [];
        foreach ($rows as $row) {
            $row->id_detalle_liquidacion_mineral = (int) $row->id;
            $row->id_liquidacion_mineral = (int) $row->id_liquidacion_mineral;
            $row->ley_elemento = (float) ($row->ley_elemento ?? 0);
            $row->precio = (float) ($row->precio ?? 0);
            $row->pagable = (float) ($row->pagable ?? 0);
            $resultado[$row->id_liquidacion_mineral][] = $row;
        }

        return $resultado;
    }

    /**
     * Reemplaza los elementos (detalles) de una liquidacion.
     *
     * @param array<int, array<string, mixed>> $detalles
     */
    public static function reemplazar_detalles_liquidacion(int $id_liquidacion_mineral, array $detalles): void
    {
        DB::table('detalle_liquidacion_mineral')
            ->where('id_liquidacion_mineral', $id_liquidacion_mineral)
            ->delete();

        foreach ($detalles as $d) {
            DetalleLiquidacionMineral::insert([
                'id_liquidacion_mineral' => $id_liquidacion_mineral,
                'elemento_quimico' => (string) $d['elemento_quimico'],
                'ley_elemento' => (float) ($d['ley_elemento'] ?? 0),
                'unidad_medida' => $d['unidad_medida'] ?? null,
                'precio' => (float) ($d['precio'] ?? 0),
                'unidad_medida_precio' => $d['unidad_medida_precio'] ?? null,
                'pagable' => round((float) ($d['pagable'] ?? 0), 2),
            ]);
        }
    }

    /**
     * Registra una liquidacion de mineral.
     *
     * @param array<string, mixed> $d
     */
    public static function registrar_liquidacion(array $d): int
    {
        return LiquidacionMineral::insertGetId([
            'id_despacho_mineral' => (int) $d['id_despacho_mineral'],
            'id_cliente' => (int) $d['id_cliente'],
            'id_empleado_registro' => (int) $d['id_empleado_registro'],
            'codigo_liquidacion' => (string) $d['codigo_liquidacion'],
            'fecha_liquidacion' => (string) $d['fecha_liquidacion'],
            'fecha_fijacion' => isset($d['fecha_fijacion']) && $d['fecha_fijacion'] !== ''
                ? (string) $d['fecha_fijacion']
                : null,
            'porcentaje_igv' => (float) ($d['porcentaje_igv'] ?? 0),
            'porcentaje_detraccion' => (float) ($d['porcentaje_detraccion'] ?? 0),
            'peso_humedo' => (float) ($d['peso_humedo'] ?? 0),
            'porcentaje_humedad' => (float) ($d['porcentaje_humedad'] ?? 0),
            'peso_seco' => (float) ($d['peso_seco'] ?? 0),
            'merma' => (float) ($d['merma'] ?? 0),
            'peso_seco_neto' => (float) ($d['peso_seco_neto'] ?? 0),
            'total_pagables' => round((float) ($d['total_pagables'] ?? 0), 2),
            'total_deducciones' => round((float) ($d['total_deducciones'] ?? 0), 2),
            'valor_por_tonelada' => round((float) ($d['valor_por_tonelada'] ?? 0), 2),
            'subtotal' => round((float) ($d['subtotal'] ?? 0), 2),
            'igv' => round((float) ($d['igv'] ?? 0), 2),
            'total' => round((float) ($d['total'] ?? 0), 2),
            'detraccion' => round((float) ($d['detraccion'] ?? 0), 2),
            'neto' => round((float) ($d['neto'] ?? 0), 2),
            'observaciones' => isset($d['observaciones']) && $d['observaciones'] !== ''
                ? (string) $d['observaciones']
                : null,
            'created_at' => now()->toDateTimeString(),
            'estado' => EstadoLiquidacionMineral::Borrador->value,
        ]);
    }

    /**
     * Actualiza una liquidacion de mineral.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_liquidacion(array $d): void
    {
        $actualizaciones = [
            'id_cliente' => (int) $d['id_cliente'],
            'codigo_liquidacion' => (string) $d['codigo_liquidacion'],
            'fecha_liquidacion' => (string) $d['fecha_liquidacion'],
            'fecha_fijacion' => isset($d['fecha_fijacion']) && $d['fecha_fijacion'] !== ''
                ? (string) $d['fecha_fijacion']
                : null,
            'porcentaje_igv' => (float) ($d['porcentaje_igv'] ?? 0),
            'porcentaje_detraccion' => (float) ($d['porcentaje_detraccion'] ?? 0),
            'peso_humedo' => (float) ($d['peso_humedo'] ?? 0),
            'porcentaje_humedad' => (float) ($d['porcentaje_humedad'] ?? 0),
            'peso_seco' => (float) ($d['peso_seco'] ?? 0),
            'merma' => (float) ($d['merma'] ?? 0),
            'peso_seco_neto' => (float) ($d['peso_seco_neto'] ?? 0),
            'total_pagables' => round((float) ($d['total_pagables'] ?? 0), 2),
            'total_deducciones' => round((float) ($d['total_deducciones'] ?? 0), 2),
            'valor_por_tonelada' => round((float) ($d['valor_por_tonelada'] ?? 0), 2),
            'subtotal' => round((float) ($d['subtotal'] ?? 0), 2),
            'igv' => round((float) ($d['igv'] ?? 0), 2),
            'total' => round((float) ($d['total'] ?? 0), 2),
            'detraccion' => round((float) ($d['detraccion'] ?? 0), 2),
            'neto' => round((float) ($d['neto'] ?? 0), 2),
            'observaciones' => isset($d['observaciones']) && $d['observaciones'] !== ''
                ? (string) $d['observaciones']
                : null,
        ];

        DB::table('liquidacion_mineral')
            ->where('id', (int) $d['id_liquidacion_mineral'])
            ->update($actualizaciones);
    }

    /**
     * Elimina una liquidacion de mineral y sus detalles.
     */
    public static function eliminar_liquidacion(int $id_liquidacion_mineral): void
    {
        DB::transaction(function () use ($id_liquidacion_mineral) {
            DB::table('detalle_liquidacion_mineral')
                ->where('id_liquidacion_mineral', $id_liquidacion_mineral)
                ->delete();

            DB::table('liquidacion_mineral')
                ->where('id', $id_liquidacion_mineral)
                ->delete();
        });
    }

    /**
     * Actualiza el estado derivado de una liquidacion.
     */
    public static function actualizar_estado_liquidacion(int $id_liquidacion_mineral, string $estado): void
    {
        DB::table('liquidacion_mineral')
            ->where('id', $id_liquidacion_mineral)
            ->update(['estado' => $estado]);
    }

    /**
     * Liquidaciones asociadas a cada comprobante de liquidacion.
     *
     * @param array<int, mixed> $ids_comprobantes
     * @return array<int, array<object>>
     */
    public static function get_liquidaciones_por_comprobante(array $ids_comprobantes): array
    {
        if (empty($ids_comprobantes)) {
            return [];
        }

        $rows = DB::table('liquidacion_mineral')
            ->whereIn('id', $ids_comprobantes)
            ->orderBy('id', 'asc')
            ->get();

        $resultado = [];
        foreach ($rows as $row) {
            $resultado[(int) $row->id][] = $row;
        }

        return $resultado;
    }

    /**
     * Comprobante de liquidacion asociado a una liquidacion.
     */
    public static function get_comprobante_de_liquidacion(int $id_liquidacion_mineral): ?object
    {
        return DB::table('comprobante_liquidacion_despacho')
            ->where('id_liquidacion_mineral', $id_liquidacion_mineral)
            ->orderBy('id', 'asc')
            ->first();
    }
}
