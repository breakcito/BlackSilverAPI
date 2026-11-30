<?php

namespace App\Data;

use App\Shared\Enums\Carbon\TipoOperacionGrupoGastos;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Operaciones agrupadas de produccion de carbon.
 *
 * Un grupo reune varios zarandeos (o varios blendings) que pertenecen a la
 * misma operacion, porque se hacen compartiendo la misma maquinaria o el mismo
 * personal. Los gastos de produccion se registran una sola vez contra el
 * grupo, no uno por operacion.
 *
 * Este es el UNICO lugar que sabe que es una operacion agrupada: lo usan el
 * modulo de produccion (para listar y exportar gastos) y el modulo de
 * balances (para describir de donde sale el gasto).
 *
 * A diferencia del resto del modulo, aca NO se arma el desglose con
 * `GROUP_CONCAT`: esa funcion trunca en silencio a 1024 caracteres
 * (`group_concat_max_len`), asi que un grupo grande perderia operaciones sin
 * avisar. El desglose se arma en PHP con la lista completa.
 */
class OperacionesAgrupadasCarbonData
{
    /**
     * Tabla derivada con los miembros de cada operacion agrupada.
     *
     * Trae lo que el usuario puede reconocer de cada operacion: su fecha, el
     * almacen donde se hizo, el correlativo (en los blendings), las toneladas
     * involucradas y el tipo de carbon.
     *
     * Las columnas de texto van envueltas en `CONVERT(... USING utf8mb4)`:
     * el esquema mezcla `utf8mb4_general_ci` y `utf8mb4_0900_ai_ci` y la
     * conexion usa `utf8mb4_unicode_ci`, asi que el `UNION` de una cadena
     * con una columna fallaria por "Illegal mix of collations". Con el
     * `CONVERT` las dos mitades del union quedan con la misma collation.
     */
    public static function sql_miembros(): string
    {
        return '
            SELECT
                u.id_grupo_gastos,
                u.tipo,
                DATE(u.fecha) AS fecha,
                u.etiqueta,
                u.id_almacen,
                u.almacen_nombre,
                u.correlativo,
                u.cantidad,
                u.tipo_carbon_nombre
            FROM (
                SELECT
                    z.id_grupo_gastos,
                    "' . TipoOperacionGrupoGastos::Zarandeo->value . '" AS tipo,
                    z.fecha_hora_zarandeo AS fecha,
                    CONVERT(CONCAT("Zarandeo ", DATE(z.fecha_hora_zarandeo)) USING utf8mb4) AS etiqueta,
                    z.id_almacen,
                    CONVERT(a.nombre USING utf8mb4) AS almacen_nombre,
                    CONVERT(CAST(NULL AS CHAR(64)) USING utf8mb4) AS correlativo,
                    z.cantidad_zarandeada AS cantidad,
                    CONVERT(tc.nombre USING utf8mb4) AS tipo_carbon_nombre
                FROM zarandeo_carbon z
                LEFT JOIN almacen a ON a.id = z.id_almacen
                LEFT JOIN tipo_carbon tc ON tc.id = z.id_tipo_carbon
                WHERE z.id_grupo_gastos IS NOT NULL

                UNION ALL

                SELECT
                    b.id_grupo_gastos,
                    "' . TipoOperacionGrupoGastos::Blending->value . '" AS tipo,
                    b.fecha_hora_blending AS fecha,
                    CONVERT(COALESCE(b.correlativo, CONCAT("Blending ", DATE(b.fecha_hora_blending))) USING utf8mb4) AS etiqueta,
                    b.id_almacen,
                    CONVERT(a.nombre USING utf8mb4) AS almacen_nombre,
                    CONVERT(b.correlativo USING utf8mb4) AS correlativo,
                    b.stock_actual AS cantidad,
                    CONVERT(tc.nombre USING utf8mb4) AS tipo_carbon_nombre
                FROM blending_carbon b
                LEFT JOIN almacen a ON a.id = b.id_almacen
                LEFT JOIN tipo_carbon tc ON tc.id = b.id_tipo_carbon
                WHERE b.id_grupo_gastos IS NOT NULL
                  AND (b.estado IS NULL OR b.estado <> "Eliminado")
            ) u
        ';
    }

    /**
     * Operaciones agrupadas de los grupos indicados, indexadas por
     * `id_grupo_gastos`.
     *
     * Cada grupo trae: su tipo, cuantas operaciones agrupa, la fecha de la
     * primera y de la ultima, el almacen (si todas las operaciones son del
     * mismo) y el detalle de cada operacion.
     *
     * @param array<int, int> $idsGrupo
     * @return array<int, array<string, mixed>>
     */
    public static function get_operaciones(array $idsGrupo): array
    {
        $idsGrupo = array_values(array_unique(array_filter(array_map('intval', $idsGrupo))));

        if (empty($idsGrupo)) {
            return [];
        }

        // Tipo de cada grupo: es el dato autoritativo (el grupo es el que
        // define si agrupa zarandeos o blendings).
        $filasGrupo = DB::select(
            'SELECT id AS id_grupo_gastos, tipo FROM grupo_gastos WHERE id IN (' .
            implode(',', array_fill(0, count($idsGrupo), '?')) . ')',
            $idsGrupo
        );

        $grupos = [];
        foreach ($filasGrupo as $fila) {
            $id = (int) $fila->id_grupo_gastos;
            $grupos[$id] = [
                'id' => $id,
                'tipo' => (string) $fila->tipo,
                'miembros' => 0,
                'fecha_inicio' => null,
                'fecha_fin' => null,
                'almacen_id' => null,
                'almacen_nombre' => null,
                'operaciones' => [],
            ];
        }

        $filas = DB::select(
            'SELECT * FROM (' . self::sql_miembros() . ') m
             WHERE m.id_grupo_gastos IN (' . implode(',', array_fill(0, count($idsGrupo), '?')) . ')
             ORDER BY m.id_grupo_gastos, m.fecha',
            $idsGrupo
        );

        // Almacenes del grupo: si todas las operaciones son del mismo, ese es
        // el almacen del gasto; si el grupo abarca varios, no hay uno solo.
        $almacenes = [];

        foreach ($filas as $fila) {
            $id = (int) $fila->id_grupo_gastos;

            if (!isset($grupos[$id])) {
                // Grupo sin registro en `grupo_gastos`: no se puede saber el
                // tipo de operacion, asi que no se describe.
                continue;
            }

            $fecha = (string) $fila->fecha;
            $idAlmacen = $fila->id_almacen !== null ? (int) $fila->id_almacen : null;

            $grupos[$id]['miembros']++;
            $grupos[$id]['fecha_inicio'] = $grupos[$id]['fecha_inicio'] === null
                ? $fecha
                : min($grupos[$id]['fecha_inicio'], $fecha);
            $grupos[$id]['fecha_fin'] = $grupos[$id]['fecha_fin'] === null
                ? $fecha
                : max($grupos[$id]['fecha_fin'], $fecha);

            $almacenes[$id][] = $idAlmacen;

            $grupos[$id]['operaciones'][] = [
                'tipo' => (string) $fila->tipo,
                'correlativo' => $fila->correlativo !== null ? (string) $fila->correlativo : null,
                'fecha' => $fecha,
                'almacen' => $fila->almacen_nombre !== null ? (string) $fila->almacen_nombre : null,
                'cantidad' => $fila->cantidad !== null ? (float) $fila->cantidad : null,
                'tipo_carbon' => $fila->tipo_carbon_nombre !== null ? (string) $fila->tipo_carbon_nombre : null,
            ];
        }

        foreach ($grupos as $id => $grupo) {
            $ids = array_values(array_unique(array_filter(
                $almacenes[$id] ?? [],
                fn ($v) => $v !== null
            )));

            $grupos[$id]['almacen_id'] = count($ids) === 1 ? $ids[0] : null;
            $grupos[$id]['almacen_nombre'] = count($ids) === 1
                ? ($grupo['operaciones'][0]['almacen'] ?? null)
                : null;
        }

        return $grupos;
    }

    /**
     * Etiqueta legible de una operacion agrupada.
     *
     * "Operacion agrupada · 3 zarandeos (26 nov 2026)". Cuando el grupo
     * abarca varios dias se muestra el rango. Si el grupo quedo sin
     * operaciones, se dice eso: nunca se muestra un id del grupo.
     *
     * @param array<string, mixed> $grupo
     */
    public static function etiqueta(array $grupo): string
    {
        $miembros = (int) ($grupo['miembros'] ?? 0);

        if ($miembros === 0) {
            return 'Operación agrupada sin operaciones vinculadas';
        }

        $esBlending = ($grupo['tipo'] ?? '') === TipoOperacionGrupoGastos::Blending->value;
        $conteo = $miembros . ' ' . ($miembros === 1
            ? ($esBlending ? 'blending' : 'zarandeo')
            : ($esBlending ? 'blendings' : 'zarandeos'));

        $rango = self::rango_fechas(
            $grupo['fecha_inicio'] ?? null,
            $grupo['fecha_fin'] ?? null
        );

        return 'Operación agrupada · ' . $conteo . ($rango !== '' ? ' (' . $rango . ')' : '');
    }

    /**
     * Rango de fechas en texto: "26 nov 2026" o "26 - 28 nov 2026".
     */
    public static function rango_fechas(?string $inicio, ?string $fin): string
    {
        if ($inicio === null || $inicio === '') {
            return '';
        }

        $fechaFin = ($fin === null || $fin === '') ? $inicio : $fin;

        if ($fechaFin === $inicio) {
            return self::formatear_fecha($inicio);
        }

        $inicioFormateada = self::formatear_fecha($inicio);
        $finFormateada = self::formatear_fecha($fechaFin);

        // Mismo mes y ano: "26 - 28 nov 2026".
        if (substr($inicioFormateada, 4) === substr($finFormateada, 4)) {
            $dia = strtok($inicioFormateada, ' ');
            $resto = trim(substr($inicioFormateada, strlen($dia)));

            return $dia . ' - ' . $finFormateada;
        }

        return $inicioFormateada . ' - ' . $finFormateada;
    }

    /**
     * Fecha en formato largo en espanol: "26 nov 2026".
     */
    private static function formatear_fecha(string $fecha): string
    {
        try {
            $fechaCarbon = Carbon::parse($fecha);
        } catch (\Exception $e) {
            return $fecha;
        }

        // Mismo formato que usa el front (dayjs con locale es): "26 nov 2026".
        $meses = [
            1 => 'ene',
            2 => 'feb',
            3 => 'mar',
            4 => 'abr',
            5 => 'may',
            6 => 'jun',
            7 => 'jul',
            8 => 'ago',
            9 => 'sep',
            10 => 'oct',
            11 => 'nov',
            12 => 'dic',
        ];

        return $fechaCarbon->format('d') . ' ' . ($meses[(int) $fechaCarbon->format('n')] ?? '') . ' ' . $fechaCarbon->format('Y');
    }
}
