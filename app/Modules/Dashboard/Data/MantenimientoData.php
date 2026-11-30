<?php

namespace App\Modules\Dashboard\Data;

use Illuminate\Support\Facades\DB;

/**
 * Indicadores 2 y 9: activos y mantenimiento.
 *
 * - 2: alertas de mantenimiento proximo y vencido (maquinaria con control por
 *      horometro, odometro o vueltas).
 * - 9: costo de mantenimiento del periodo y su composicion (mano de obra,
 *      otros gastos e insumos consumidos).
 *
 * No existe el concepto "maquinaria" en el sistema: el universo es todo
 * `activo_fijo` cuya categoria declara al menos un control de uso, porque
 * es la categoria la que define contra que se mide el mantenimiento.
 */
class MantenimientoData
{
    /** Umbral de horas que define la alerta critica de un horometro. */
    private const UMBRAL_HORAS_CRITICO = 50.0;

    /** Porcentaje de intervalo restante que dispara la alerta critica. */
    private const PORCENTAJE_CRITICO = 10.0;

    /** Porcentaje de intervalo restante que dispara la alerta de proximidad. */
    private const PORCENTAJE_PROXIMO = 25.0;

    /**
     * Activos con umbral de mantenimiento evaluated.
     *
     * Devuelve TODOS los activos evaluables (tambien los que estan en "OK")
     * para que el resumen pueda contar umbrales desalineados, que son un
     * riesgo invisible.
     *
     * Cada activo trae TODAS sus dimensiones de control (horometro,
     * odometro, vueltas): una misma maquinaria puede llevar dos y el usuario
     * tiene que ver el estado de cada una, no solo la mas urgente.
     */
    public static function get_alertas_mantenimiento(): array
    {
        $sql = '
        SELECT
            af.id AS id_activo_fijo,
            af.codigo,
            af.correlativo,
            af.estado AS estado_activo,
            af.id_almacen,
            a.nombre AS almacen,
            af.id_mina,
            mi.nombre AS mina,
            p.nombre AS producto,
            af.total_horas,
            af.proxima_advertencia_horas,
            af.intervalo_mantenimiento_horas,
            af.total_kilometros,
            af.proxima_advertencia_kilometros,
            af.intervalo_mantenimiento_kilometros,
            af.total_vueltas,
            af.proxima_advertencia_vueltas,
            af.intervalo_mantenimiento_vueltas,
            cat.control_por_horometro,
            cat.control_por_odometro,
            cat.control_por_vueltas
        FROM activo_fijo af
        INNER JOIN producto p ON p.id = af.id_producto
        INNER JOIN categoria cat ON cat.id = p.id_categoria
        LEFT JOIN almacen a ON a.id = af.id_almacen
        LEFT JOIN mina mi ON mi.id = af.id_mina
        WHERE af.estado <> "Dado de Baja"
          AND af.estado <> "Eliminado"
          AND (
                cat.control_por_horometro = 1
             OR cat.control_por_odometro = 1
             OR cat.control_por_vueltas = 1
          )
          AND (
                af.proxima_advertencia_horas IS NOT NULL
             OR af.proxima_advertencia_kilometros IS NOT NULL
             OR af.proxima_advertencia_vueltas IS NOT NULL
          )
        ';

        $params = [];

        $rows = DB::select($sql, $params);

        $evaluados = [];

        foreach ($rows as $row) {
            $dimensiones = [];

            if ((bool) $row->control_por_horometro) {
                $dimensiones[] = self::evaluar_dimension(
                    $row->total_horas,
                    $row->proxima_advertencia_horas,
                    $row->intervalo_mantenimiento_horas,
                    'horas'
                );
            }

            if ((bool) $row->control_por_odometro) {
                $dimensiones[] = self::evaluar_dimension(
                    $row->total_kilometros,
                    $row->proxima_advertencia_kilometros,
                    $row->intervalo_mantenimiento_kilometros,
                    'kilometros'
                );
            }

            if ((bool) $row->control_por_vueltas) {
                $dimensiones[] = self::evaluar_dimension(
                    $row->total_vueltas,
                    $row->proxima_advertencia_vueltas,
                    $row->intervalo_mantenimiento_vueltas,
                    'vueltas'
                );
            }

            $dimensiones = array_values(array_filter($dimensiones));

            if (empty($dimensiones)) {
                continue;
            }

            // La dimension que dispara es la de peor nivel; a igual nivel, la
            // que tenga menos porcentaje restante.
            usort($dimensiones, function (array $a, array $b) {
                $prioridad = self::prioridad_nivel($a['nivel']) <=> self::prioridad_nivel($b['nivel']);

                if ($prioridad !== 0) {
                    return $prioridad;
                }

                return $a['porcentaje_restante'] <=> $b['porcentaje_restante'];
            });

            $principal = $dimensiones[0];

            $evaluados[] = [
                'id_activo_fijo' => (int) $row->id_activo_fijo,
                'codigo' => $row->codigo !== null ? (string) $row->codigo : null,
                'correlativo' => $row->correlativo !== null ? (string) $row->correlativo : null,
                'producto' => (string) $row->producto,
                'estado_activo' => (string) $row->estado_activo,
                'id_almacen' => $row->id_almacen !== null ? (int) $row->id_almacen : null,
                'almacen' => $row->almacen !== null ? (string) $row->almacen : null,
                'id_mina' => $row->id_mina !== null ? (int) $row->id_mina : null,
                'mina' => $row->mina !== null ? (string) $row->mina : null,
                // Todas las dimensiones, en el orden en que se evaluaron.
                'dimensiones' => $dimensiones,
                // La dimension que dispara y el peor nivel de la maquina.
                'dimension' => $principal['dimension'],
                'nivel' => $principal['nivel'],
                'porcentaje_restante' => $principal['porcentaje_restante'],
            ];
        }

        return $evaluados;
    }

    /**
     * Prioridad de un nivel de alerta: mientras menor, mas urgente.
     */
    private static function prioridad_nivel(string $nivel): int
    {
        return match ($nivel) {
            'Vencido' => 0,
            'Crítico' => 1,
            'Próximo' => 2,
            default => 3,
        };
    }

    /**
     * Evalua una dimension de control (horas, kilometros o vueltas).
     *
     * `proxima_advertencia_X` es la lectura en la que toca el proximo
     * servicio: el modulo de Activos Fijos la calcula como
     * `total_actual + intervalo` cuando se configura el intervalo y la
     * reprograma igual al registrar un mantenimiento. Lo que queda es
     * `umbral - total`, es decir, las unidades que faltan para el servicio.
     *
     * El dashboard usa EXACTAMENTE el mismo umbral que el modulo de Activos
     * Fijos: si los dos recursos se contradicen, es peor que no tener
     * dashboard.
     *
     * Criterio de alerta:
     * - HOROMETRO: critico a 50 horas o menos de distancia, que es lo que
     *   pidio el cliente para poder programar el mantenimiento con tiempo.
     * - Las otras dimensiones (kilometros, vueltas) no tienen un umbral
     *   absoluto pactado, asi que se miden por porcentaje del intervalo.
     *
     * Devuelve null cuando el activo no tiene umbral o intervalo configurado
     * en esa dimension: sin intervalo no hay forma de saber cuando tocar.
     *
     * @param mixed $total     Contador acumulado del activo.
     * @param mixed $umbral    Lectura en la que toca el servicio.
     * @param mixed $intervalo Cada quantas unidades toca el servicio.
     */
    private static function evaluar_dimension(
        mixed $total,
        mixed $umbral,
        mixed $intervalo,
        string $dimension
    ): ?array {
        if ($umbral === null || $intervalo === null) {
            return null;
        }

        $total = (float) $total;
        $umbral = (float) $umbral;
        $intervalo = (float) $intervalo;

        if ($intervalo <= 0) {
            return null;
        }

        $restantes = $umbral - $total;
        $porcentaje = ($restantes / $intervalo) * 100;

        if ($restantes < 0) {
            $nivel = 'Vencido';
        } elseif ($dimension === 'horas' && $restantes <= self::UMBRAL_HORAS_CRITICO) {
            $nivel = 'Crítico';
        } elseif ($porcentaje <= self::PORCENTAJE_CRITICO) {
            $nivel = 'Crítico';
        } elseif ($porcentaje <= self::PORCENTAJE_PROXIMO) {
            $nivel = 'Próximo';
        } else {
            $nivel = 'OK';
        }

        return [
            'dimension' => $dimension,
            'total' => round($total, 2),
            // Lectura en la que toca el servicio.
            'servicio' => round($umbral, 2),
            'restantes' => round($restantes, 2),
            'porcentaje_restante' => round($porcentaje, 1),
            'nivel' => $nivel,
        ];
    }
}
