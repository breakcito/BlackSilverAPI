<?php

namespace App\Modules\VentaCarbon\Data;

use App\Models\CargaVentaCarbon;
use App\Models\KardexCarbon;
use App\Models\VentaCarbon;
use App\Modules\TamizajeCarbon\Data\BlendingCarbonData;
use App\Shared\Enums\Kardex\KardexTipoMovimiento;
use App\Shared\Enums\VentaCarbon\EstadoCargaVentaCarbon;
use App\Shared\Enums\VentaCarbon\EstadoVentaCarbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VentaCarbonData
{
    /**
     * Cache del chequeo de esquema: `kardex_carbon.id_carga_venta_carbon`
     * se agrega con SQL plano y se detecta en runtime.
     */
    private static ?bool $kardexTieneCargaVenta = null;

    /**
     * Cache de las columnas nuevas de `carga_venta_carbon`. Las migran por
     * SQL plano, asi que se detectan en runtime: si todavia no existen, el
     * listado devuelve valores neutros en vez de romperse.
     *
     * @var array<string, string>|null
     */
    private static ?array $columnasCarga = null;

    /**
     * Cache de las columnas nuevas de `carga_venta_carbon` que ya existen.
     *
     * @var string[]|null
     */
    private static ?array $columnasCargaExistentes = null;

    /**
     * Expresiones SQL de las columnas nuevas de `carga_venta_carbon`.
     *
     * @return array<string, string>
     */
    private static function columnas_carga(): array
    {
        if (self::$columnasCarga !== null) {
            return self::$columnasCarga;
        }

        $existentes = array_flip(self::listado_columnas_carga());

        $nuevas = [
            'id_liquidacion_venta_carbon' => 'NULL AS id_liquidacion_venta_carbon',
            'fue_aceptado' => '0 AS fue_aceptado',
            'precio_materia_prima' => '0 AS precio_materia_prima',
            'monto_igv' => '0 AS monto_igv',
            'total' => '0 AS total',
            'monto_detraccion' => '0 AS monto_detraccion',
            'neto_a_pagar' => '0 AS neto_a_pagar',
            'id_blending_carbon' => 'NULL AS id_blending_carbon',
        ];

        $resueltas = [];
        foreach ($nuevas as $columna => $alternativa) {
            $resueltas[$columna] = isset($existentes[$columna])
                ? 'cv.' . $columna
                : $alternativa;
        }

        self::$columnasCarga = $resueltas;

        return $resueltas;
    }

    /**
     * Columnas nuevas de `carga_venta_carbon` que ya existen en el esquema.
     *
     * @return string[]
     */
    private static function columnas_carga_existentes(): array
    {
        if (self::$columnasCargaExistentes !== null) {
            return self::$columnasCargaExistentes;
        }

        $existentes = array_flip(self::listado_columnas_carga());

        $nuevas = [
            'id_liquidacion_venta_carbon',
            'fue_aceptado',
            'precio_materia_prima',
            'monto_igv',
            'total',
            'monto_detraccion',
            'neto_a_pagar',
            'id_blending_carbon',
        ];

        $resultado = [];
        foreach ($nuevas as $columna) {
            if (isset($existentes[$columna])) {
                $resultado[] = $columna;
            }
        }

        self::$columnasCargaExistentes = $resultado;

        return $resultado;
    }

    /**
     * Listado de columnas de `carga_venta_carbon` (una sola consulta).
     *
     * @return string[]
     */
    private static function listado_columnas_carga(): array
    {
        return Schema::getColumnListing('carga_venta_carbon');
    }

    /**
     * Fuerza la resolucion del esquema de `carga_venta_carbon`.
     *
     * Se llama una vez por proceso: asi el resto de las consultas no vuelve
     * a preguntar por el esquema.
     */
    public static function resolver_esquema_carga(): void
    {
        self::columnas_carga();
        self::columnas_carga_existentes();
        self::kardex_tiene_carga_venta();
    }

    /**
     * Filtra un payload de escritura dejando solo las columnas que existen.
     *
     * @param array<string, mixed> $datos
     * @param string[] $columnas
     * @return array<string, mixed>
     */
    private static function solo_columnas_existentes(array $datos, array $columnas): array
    {
        $resultado = [];
        foreach ($columnas as $columna) {
            if (array_key_exists($columna, $datos)) {
                $resultado[$columna] = $datos[$columna];
            }
        }

        return $resultado;
    }

    private static function kardex_tiene_carga_venta(): bool
    {
        if (self::$kardexTieneCargaVenta === null) {
            self::$kardexTieneCargaVenta = in_array(
                'id_carga_venta_carbon',
                Schema::getColumnListing('kardex_carbon'),
                true
            );
        }

        return self::$kardexTieneCargaVenta;
    }

    /**
     * Lista las ventas de carbon con el arbol completo: cabecera, cargas,
     * liquidaciones, comprobantes y pagos.
     *
     * El arbol se arma con un numero fijo de consultas (independiente de
     * cuantas ventas se listan) para no caer en N+1: una para las cargas,
     * una para las liquidaciones, una para los comprobantes y una para los
     * pagos. Asi el listado muestra todo desde el primer momento, sin que
     * el usuario tenga que esperar una segunda consulta al desplegar.
     *
     * @param array{
     *   filtros?: string,
     *   id_venta_carbon?: int,
     *   id_cliente?: int,
     *   id_cliente_destino?: int,
     *   id_almacen_empresa_salida?: int,
     *   mes?: int,
     *   anio?: int
     * } $opts
     * @return array<object>
     */
    public static function get_ventas(array $opts = []): array
    {
        // El contador de liquidaciones solo existe si la tabla ya fue creada.
        $contadorLiquidaciones = Schema::hasTable('liquidacion_venta_carbon')
            ? '(SELECT COUNT(*) FROM liquidacion_venta_carbon lv WHERE lv.id_venta_carbon = vc.id) AS cantidad_liquidaciones'
            : '0 AS cantidad_liquidaciones';

        $sql = '
            SELECT
                vc.id AS id_venta_carbon,
                vc.correlativo,
                vc.numero_correlativo,
                vc.id_empresa,
                e.razon_social AS empresa,
                e.ruc AS empresa_ruc,
                vc.id_cliente,
                c.razon_social AS cliente,
                c.ruc AS cliente_ruc,
                vc.id_cliente_destino,
                cd.razon_social AS cliente_destino,
                cd.ruc AS cliente_destino_ruc,
                cd.dni AS cliente_destino_dni,
                vc.id_almacen_empresa_salida,
                ae.nombre AS almacen_empresa_salida,
                vc.id_almacen_cliente_llegada,
                acc.direccion AS almacen_cliente_llegada,
                vc.id_empleado_registro,
                CONCAT(er.nombre, " ", er.apellido) AS empleado_registro,
                vc.porcentaje_igv,
                vc.porcentaje_detraccion,
                vc.created_at,
                (
                    SELECT COUNT(*)
                    FROM carga_venta_carbon cv
                    WHERE cv.id_venta_carbon = vc.id
                ) AS cantidad_cargas,
                (
                    SELECT COUNT(*)
                    FROM carga_venta_carbon cv
                    WHERE cv.id_venta_carbon = vc.id
                      AND cv.estado <> :estado_en_camino
                ) AS cantidad_cargas_confirmadas,
                (
                    SELECT COALESCE(SUM(cv.cantidad_toneladas), 0)
                    FROM carga_venta_carbon cv
                    WHERE cv.id_venta_carbon = vc.id
                ) AS total_toneladas,
                (
                    SELECT COALESCE(SUM(cv.cantidad_toneladas), 0)
                    FROM carga_venta_carbon cv
                    WHERE cv.id_venta_carbon = vc.id
                      AND cv.estado <> :estado_en_camino_2
                ) AS total_toneladas_confirmadas,
                (
                    SELECT COALESCE(SUM(cv.subtotal), 0)
                    FROM carga_venta_carbon cv
                    WHERE cv.id_venta_carbon = vc.id
                ) AS total_subtotal,
                (
                    SELECT COALESCE(SUM(cv.total), 0)
                    FROM carga_venta_carbon cv
                    WHERE cv.id_venta_carbon = vc.id
                ) AS total_total,
                ' . $contadorLiquidaciones . '
            FROM venta_carbon vc
            INNER JOIN empresa e ON e.id = vc.id_empresa
            LEFT JOIN cliente c ON c.id = vc.id_cliente
            LEFT JOIN cliente cd ON cd.id = vc.id_cliente_destino
            LEFT JOIN almacen ae ON ae.id = vc.id_almacen_empresa_salida
            LEFT JOIN almacen_carbon_cliente acc ON acc.id = vc.id_almacen_cliente_llegada
            LEFT JOIN empleado er ON er.id = vc.id_empleado_registro
            WHERE 1 = 1
        ';

        $params = [
            'estado_en_camino' => EstadoCargaVentaCarbon::EnCamino->value,
            'estado_en_camino_2' => EstadoCargaVentaCarbon::EnCamino->value,
        ];

        if (!empty($opts['id_venta_carbon'])) {
            $sql .= ' AND vc.id = :id_venta_carbon';
            $params['id_venta_carbon'] = (int) $opts['id_venta_carbon'];
        }
        if (!empty($opts['id_cliente'])) {
            $sql .= ' AND vc.id_cliente = :id_cliente';
            $params['id_cliente'] = (int) $opts['id_cliente'];
        }
        if (!empty($opts['id_cliente_destino'])) {
            $sql .= ' AND vc.id_cliente_destino = :id_cliente_destino';
            $params['id_cliente_destino'] = (int) $opts['id_cliente_destino'];
        }
        if (!empty($opts['id_almacen_empresa_salida'])) {
            $sql .= ' AND vc.id_almacen_empresa_salida = :id_almacen_empresa_salida';
            $params['id_almacen_empresa_salida'] = (int) $opts['id_almacen_empresa_salida'];
        }

        $filtros = trim((string) ($opts['filtros'] ?? ''));
        if ($filtros !== '') {
            // Los prepares nativos de PDO no admiten reutilizar un marcador
            // con nombre: cada LIKE lleva el suyo.
            $q = '%' . $filtros . '%';

            $condiciones = [
                'vc.correlativo LIKE :q1',
                'c.razon_social LIKE :q2',
                'cd.razon_social LIKE :q3',
                'e.razon_social LIKE :q4',
            ];

            $params['q1'] = $q;
            $params['q2'] = $q;
            $params['q3'] = $q;
            $params['q4'] = $q;

            // El codigo de la orden de compra vive en la liquidacion: se
            // busca ahi solo si la tabla ya existe.
            if (Schema::hasTable('liquidacion_venta_carbon')) {
                $condiciones[] = 'EXISTS (
                    SELECT 1
                    FROM liquidacion_venta_carbon lv
                    WHERE lv.id_venta_carbon = vc.id
                      AND (lv.codigo_orden_compra LIKE :q5 OR lv.numero_reporte LIKE :q6)
                )';
                $params['q5'] = $q;
                $params['q6'] = $q;
            }

            $sql .= ' AND (' . implode(' OR ', $condiciones) . ')';
        }

        $mes = isset($opts['mes']) ? (int) $opts['mes'] : 0;
        $anio = isset($opts['anio']) ? (int) $opts['anio'] : 0;
        if ($mes > 0 && $anio > 0) {
            $sql .= ' AND MONTH(vc.created_at) = :mes AND YEAR(vc.created_at) = :anio';
            $params['mes'] = $mes;
            $params['anio'] = $anio;
        } elseif ($anio > 0) {
            $sql .= ' AND YEAR(vc.created_at) = :anio';
            $params['anio'] = $anio;
        }

        $sql .= ' ORDER BY vc.id DESC';

        $rows = DB::select($sql, $params);
        if (empty($rows)) {
            return [];
        }

        $ids = array_map(fn ($r) => (int) $r->id_venta_carbon, $rows);

        $cargasPorVenta = self::get_cargas_por_venta($ids);
        $liquidacionesPorVenta = VentaCarbonPagosData::get_liquidaciones_por_venta($ids);

        foreach ($rows as $row) {
            $idVenta = (int) $row->id_venta_carbon;
            $cargas = $cargasPorVenta[$idVenta] ?? [];
            $liquidaciones = $liquidacionesPorVenta[$idVenta] ?? [];

            // Cada liquidacion expone las cargas que la componen. Las cargas
            // ya vienen cargadas desde `get_cargas_por_venta`, asi que solo
            // se agrupan por id de liquidacion.
            $cargasPorLiquidacion = [];
            foreach ($cargas as $carga) {
                $idLiquidacion = (int) ($carga->id_liquidacion_venta_carbon ?? 0);
                if ($idLiquidacion > 0) {
                    $cargasPorLiquidacion[$idLiquidacion][] = $carga;
                }
            }

            foreach ($liquidaciones as &$liquidacion) {
                $idLiquidacion = (int) $liquidacion->id_liquidacion_venta_carbon;
                $liquidacion->cargas = $cargasPorLiquidacion[$idLiquidacion] ?? [];
            }
            unset($liquidacion);

            $row->cargas = $cargas;
            $row->liquidaciones = $liquidaciones;
            $row->estado = self::resolver_estado_venta($cargas);
        }

        return $rows;
    }

    /**
     * Obtiene una venta por su id con el arbol completo de cargas,
     * liquidaciones, comprobantes y pagos.
     */
    public static function get_venta_por_id(int $id_venta_carbon): ?object
    {
        $rows = self::get_ventas([
            'id_venta_carbon' => $id_venta_carbon,
        ]);

        return $rows[0] ?? null;
    }

    /**
     * Trae las cargas de varias ventas en una sola consulta (evita N+1).
     * @param int[] $ids_venta
     * @return array<int, array<object>> Indexado por id de venta.
     */
    public static function get_cargas_por_venta(array $ids_venta): array
    {
        if (empty($ids_venta)) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($ids_venta) as $i => $id) {
            $key = 'id_venta_' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = (int) $id;
        }
        $inClause = implode(',', $placeholders);
        $cols = self::columnas_carga();

        // Columna de enlace al blending: si todavia no existe (SQL plano
        // pendiente) las cargas salen sin blending y sin el JOIN.
        $colBlending = $cols['id_blending_carbon'];
        $tieneBlending = $colBlending !== 'NULL AS id_blending_carbon';
        $joinBlending = $tieneBlending
            ? 'LEFT JOIN blending_carbon bc ON bc.id = ' . $colBlending
            : '';
        $selBlending = $tieneBlending ? $colBlending : 'NULL AS id_blending_carbon';

        // Las columnas del blending solo se piden si el JOIN existe: si no,
        // MySQL no encontraria la tabla `bc`.
        $selBlendingCorrelativo = $tieneBlending
            ? 'bc.correlativo AS blending_correlativo'
            : 'NULL AS blending_correlativo';
        $selBlendingCeniza = $tieneBlending
            ? 'bc.porcentaje_ceniza AS blending_porcentaje_ceniza'
            : 'NULL AS blending_porcentaje_ceniza';
        $selBlendingStock = $tieneBlending
            ? 'bc.stock_actual AS blending_stock_actual'
            : 'NULL AS blending_stock_actual';

        $sql = '
            SELECT
                cv.id AS id_carga_venta_carbon,
                cv.id_venta_carbon,
                cv.id_empleado_registro,
                CONCAT(e.nombre, " ", e.apellido) AS empleado_registro,
                ' . $selBlending . ',
                ' . $selBlendingCorrelativo . ',
                ' . $selBlendingCeniza . ',
                ' . $selBlendingStock . ',
                cv.id_tipo_carbon,
                tce.nombre AS tipo_carbon,
                tce.codigo AS tipo_carbon_codigo,
                cv.id_vehiculo_carbon,
                veh.placa AS vehiculo_placa,
                veh.tipo_vehiculo AS vehiculo_tipo,
                m.nombre AS vehiculo_marca,
                cv.cantidad_toneladas,
                cv.segunda_placa,
                cv.fecha_hora_salida,
                cv.fecha_hora_ingreso,
                cv.guia_remitente,
                cv.guia_transportista,
                cv.codigo_ticket_balanza,
                cv.observacion,
                cv.porcentaje_ceniza,
                cv.porcentaje_humedad,
                cv.porcentaje_azufre,
                cv.porcentaje_pizarra,
                cv.analisis_granulometria,
                ' . $cols['fue_aceptado'] . ',
                ' . $cols['id_liquidacion_venta_carbon'] . ',
                cv.precio_base,
                cv.descuento,
                cv.bono,
                ' . $cols['precio_materia_prima'] . ',
                cv.subtotal,
                ' . $cols['monto_igv'] . ',
                ' . $cols['total'] . ',
                ' . $cols['monto_detraccion'] . ',
                ' . $cols['neto_a_pagar'] . ',
                cv.evidencias,
                cv.estado,
                cv.created_at
            FROM carga_venta_carbon cv
            LEFT JOIN empleado e ON e.id = cv.id_empleado_registro
            LEFT JOIN tipo_carbon tce ON tce.id = cv.id_tipo_carbon
            LEFT JOIN vehiculo_carbon veh ON veh.id = cv.id_vehiculo_carbon
            LEFT JOIN marca m ON m.id = veh.id_marca
            ' . $joinBlending . '
            WHERE cv.id_venta_carbon IN (' . $inClause . ')
            ORDER BY cv.id ASC
        ';

        $rows = DB::select($sql, $params);

        $resultado = [];
        foreach ($rows as $row) {
            $row->evidencias = self::decode_json($row->evidencias ?? null);
            $row->analisis_granulometria = self::decode_json($row->analisis_granulometria ?? null);
            $row->fue_aceptado = (int) ($row->fue_aceptado ?? 0) === 1;
            $row->id_blending_carbon = $row->id_blending_carbon !== null
                ? (int) $row->id_blending_carbon
                : null;
            $resultado[(int) $row->id_venta_carbon][] = $row;
        }

        return $resultado;
    }

    /**
     * Estado derivado de la venta a partir del estado de sus cargas.
     */
    private static function resolver_estado_venta(array $cargas): string
    {
        if (empty($cargas)) {
            return EstadoVentaCarbon::SinCargas->value;
        }

        $todasConfirmadas = true;
        foreach ($cargas as $carga) {
            if (($carga->estado ?? null) !== EstadoCargaVentaCarbon::LlegadaConfirmada->value
                && ($carga->estado ?? null) !== EstadoCargaVentaCarbon::EnLiquidacion->value
                && ($carga->estado ?? null) !== EstadoCargaVentaCarbon::Pagado->value
            ) {
                $todasConfirmadas = false;
                break;
            }
        }

        return $todasConfirmadas
            ? EstadoVentaCarbon::Completada->value
            : EstadoVentaCarbon::EnCurso->value;
    }

    /**
     * Genera el siguiente correlativo anual de venta de carbon (VC-26-00001).
     *
     * Mismo formato que `CorrelativoHelper`, pero con la fila bloqueada: el
     * correlativo debe ser unico y dos ventas simultaneas no pueden tomar el
     * mismo numero. Se llama siempre dentro de la transaccion del alta.
     *
     * @return array{correlativo: string, numero_correlativo: int}
     */
    public static function generar_correlativo(): array
    {
        $anio = (int) now()->year;

        $max = DB::table('venta_carbon')
            ->whereYear('created_at', $anio)
            ->lockForUpdate()
            ->max('numero_correlativo');

        $siguiente = ((int) $max) + 1;

        return [
            'correlativo' => sprintf('VC-%s-%05d', now()->format('y'), $siguiente),
            'numero_correlativo' => $siguiente,
        ];
    }

    /**
     * Registra la venta completa: cabecera + cargas, en una sola transaccion.
     *
     * El correlativo se genera dentro de la transaccion y con la fila bloqueada
     * para que dos ventas simultaneas no obtengan el mismo numero.
     *
     * @param array<string, mixed> $cabecera
     * @param array<int, array<string, mixed>> $cargas
     */
    public static function registrar_venta(array $cabecera, array $cargas, int $id_empleado): int
    {
        return DB::transaction(function () use ($cabecera, $cargas, $id_empleado) {
            $correlativo = self::generar_correlativo();

            $idVenta = self::insert_venta([
                'id_empleado_registro' => $id_empleado,
                'id_empresa' => (int) $cabecera['id_empresa'],
                'id_cliente' => (int) $cabecera['id_cliente'],
                'id_cliente_destino' => (int) $cabecera['id_cliente_destino'],
                'id_almacen_empresa_salida' => (int) $cabecera['id_almacen_empresa_salida'],
                'id_almacen_cliente_llegada' => (int) $cabecera['id_almacen_cliente_llegada'],
                'correlativo' => $correlativo['correlativo'],
                'numero_correlativo' => $correlativo['numero_correlativo'],
                'porcentaje_igv' => (float) ($cabecera['porcentaje_igv'] ?? 0),
                'porcentaje_detraccion' => (float) ($cabecera['porcentaje_detraccion'] ?? 0),
            ]);

            if (!empty($cargas)) {
                self::insert_cargas($idVenta, $cargas, $id_empleado);
            }

            return $idVenta;
        });
    }

    /**
     * Inserta la cabecera de la venta.
     * @param array<string, mixed> $data
     */
    public static function insert_venta(array $data): int
    {
        return VentaCarbon::insertGetId([
            'id_empleado_registro' => (int) $data['id_empleado_registro'],
            'id_empresa' => (int) $data['id_empresa'],
            'id_cliente' => (int) $data['id_cliente'],
            'id_cliente_destino' => (int) $data['id_cliente_destino'],
            'id_almacen_empresa_salida' => (int) $data['id_almacen_empresa_salida'],
            'id_almacen_cliente_llegada' => (int) $data['id_almacen_cliente_llegada'],
            'correlativo' => (string) $data['correlativo'],
            'numero_correlativo' => (int) $data['numero_correlativo'],
            'porcentaje_igv' => (float) ($data['porcentaje_igv'] ?? 0),
            'porcentaje_detraccion' => (float) ($data['porcentaje_detraccion'] ?? 0),
            'created_at' => (string) ($data['created_at'] ?? now()->toDateTimeString()),
        ]);
    }

    /**
     * Inserta las cargas de una venta.
     *
     * El despacho NO mueve stock ni escribe Kardex: el asiento se genera al
     * confirmar la llegada (el carbon sigue en el patio hasta ese momento).
     *
     * @param array<int, array<string, mixed>> $cargas
     * @return array<int> IDs de las cargas insertadas
     */
    public static function insert_cargas(int $id_venta_carbon, array $cargas, int $id_empleado): array
    {
        return DB::transaction(function () use ($id_venta_carbon, $cargas, $id_empleado) {
            $venta = DB::table('venta_carbon')->where('id', $id_venta_carbon)->first();
            if ($venta === null) {
                throw new \RuntimeException('La venta no existe');
            }

            $idsCargas = [];
            foreach ($cargas as $c) {
                $idsCargas[] = self::insert_carga($id_venta_carbon, $c, $id_empleado);
            }

            return $idsCargas;
        });
    }

    /**
     * Inserta una carga en estado "En Camino".
     *
     * La carga apunta a un BLENDING: el tipo de carbon y el porcentaje de
     * ceniza se heredan de el (el usuario puede ajustar el porcentaje).
     *
     * @param array<string, mixed> $c
     */
    private static function insert_carga(int $id_venta_carbon, array $c, int $id_empleado): int
    {
        $cantidad = round((float) $c['cantidad_toneladas'], 4);

        $idBlending = (int) ($c['id_blending_carbon'] ?? 0);
        $blending = $idBlending > 0 ? BlendingCarbonData::get_blending($idBlending) : null;

        $evidenciasJson = isset($c['evidencias']) && $c['evidencias'] !== null
            ? (is_string($c['evidencias']) ? $c['evidencias'] : json_encode($c['evidencias'], JSON_UNESCAPED_UNICODE))
            : null;

        $datos = [
            'id_venta_carbon' => $id_venta_carbon,
            'id_empleado_registro' => $id_empleado,
            'id_tipo_carbon' => $blending !== null ? (int) $blending->id_tipo_carbon : null,
            'id_vehiculo_carbon' => isset($c['id_vehiculo_carbon']) && (int) $c['id_vehiculo_carbon'] > 0
                ? (int) $c['id_vehiculo_carbon']
                : null,
            'cantidad_toneladas' => $cantidad,
            'segunda_placa' => isset($c['segunda_placa']) && $c['segunda_placa'] !== ''
                ? strtoupper((string) $c['segunda_placa'])
                : null,
            'fecha_hora_salida' => (string) $c['fecha_hora_salida'],
            'fecha_hora_ingreso' => null,
            'guia_remitente' => null,
            'guia_transportista' => null,
            'codigo_ticket_balanza' => null,
            'observacion' => null,
            'porcentaje_ceniza' => isset($c['porcentaje_ceniza'])
                ? round((float) $c['porcentaje_ceniza'], 4)
                : ($blending !== null ? round((float) $blending->porcentaje_ceniza, 4) : 0),
            'porcentaje_humedad' => 0,
            'porcentaje_azufre' => 0,
            'porcentaje_pizarra' => 0,
            'analisis_granulometria' => null,
            'precio_base' => 0,
            'descuento' => 0,
            'bono' => 0,
            'subtotal' => 0,
            'evidencias' => $evidenciasJson,
            'created_at' => now()->toDateTimeString(),
            'estado' => EstadoCargaVentaCarbon::EnCamino->value,
        ];

        // Columnas de la liquidacion y del blending: solo se escriben si ya
        // existen.
        $datos = array_merge($datos, self::solo_columnas_existentes([
            'id_blending_carbon' => $idBlending > 0 ? $idBlending : null,
            'id_liquidacion_venta_carbon' => null,
            'fue_aceptado' => 0,
            'precio_materia_prima' => 0,
            'monto_igv' => 0,
            'total' => 0,
            'monto_detraccion' => 0,
            'neto_a_pagar' => 0,
        ], self::columnas_carga_existentes()));

        return CargaVentaCarbon::insertGetId($datos);
    }

    /**
     * Stock realmente despachable de un blending en un almacen de salida.
     *
     * Descuenta del stock del blending las cargas que ya salieron del patio
     * pero todavia no confirmaron su llegada: esas toneladas estan
     * comprometidas y no se pueden volver a despachar.
     *
     * @param int $idCargaExcluir Carga que se esta evaluando (para no contarse a si misma).
     */
    public static function calcular_stock_disponible_blending(
        int $id_blending,
        int $id_almacen,
        int $idCargaExcluir = 0
    ): float {
        $blending = BlendingCarbonData::get_blending($id_blending);
        if ($blending === null) {
            return 0.0;
        }

        $stockActual = (float) $blending->stock_actual;

        $comprometido = (float) DB::table('carga_venta_carbon')
            ->selectRaw('COALESCE(SUM(carga_venta_carbon.cantidad_toneladas), 0) AS total')
            ->join('venta_carbon', 'venta_carbon.id', '=', 'carga_venta_carbon.id_venta_carbon')
            ->where('venta_carbon.id_almacen_empresa_salida', $id_almacen)
            ->where('carga_venta_carbon.id_blending_carbon', $id_blending)
            ->where('carga_venta_carbon.estado', EstadoCargaVentaCarbon::EnCamino->value)
            ->when($idCargaExcluir > 0, fn ($q) => $q->where('carga_venta_carbon.id', '!=', $idCargaExcluir))
            ->value('total');

        return max(0.0, round($stockActual - (float) $comprometido, 4));
    }

    /**
     * Descuenta el stock del blending despachado y escribe el asiento de
     * Kardex.
     *
     * Se ejecuta al CONFIRMAR LA LLEGADA: el asiento queda fechado en
     * `fecha_hora_ingreso` y enlazado a la carga via
     * `kardex_carbon.id_carga_venta_carbon`.
     */
    private static function afectar_stock_salida(
        int $idAlmacen,
        int $idTipoCarbon,
        int $idCarga,
        int $idBlending,
        float $cantidad,
        string $fechaHoraSalida
    ): void {
        $blending = DB::table('blending_carbon')
            ->where('id', $idBlending)
            ->lockForUpdate()
            ->first();

        if ($blending === null) {
            throw new \RuntimeException('El blending de la carga no existe');
        }

        $stockAnterior = (float) $blending->stock_actual;

        if ($stockAnterior + 0.0001 < $cantidad) {
            throw new \RuntimeException(
                'No hay stock suficiente del blending ' . $blending->correlativo
                . ' (disponible: '
                . rtrim(rtrim(number_format($stockAnterior, 2), '0'), '.') . ' TN)'
            );
        }

        $stockResultante = round($stockAnterior - $cantidad, 4);

        DB::table('blending_carbon')
            ->where('id', $idBlending)
            ->update(['stock_actual' => max(0.0, $stockResultante)]);

        $movimiento = [
            'id_almacen' => $idAlmacen,
            'id_tipo_carbon' => $idTipoCarbon,
            // El asiento se fecha con la SALIDA de la carga: el carbon salio
            // del almacen en ese momento, no cuando llego al cliente.
            'fecha_hora_movimiento' => $fechaHoraSalida,
            'tipo_movimiento' => KardexTipoMovimiento::Salida->value,
            // La calidad no se indica en la salida de carbon: el blending es
            // una mezcla de varias calidades y no tiene una sola.
            'calidad' => null,
            'stock_anterior' => $stockAnterior,
            'cantidad_movimiento' => $cantidad,
            'stock_resultante' => max(0.0, $stockResultante),
            // El carbon no tiene metodo de costeo implementado: la salida se
            // registra con costo 0 hasta que exista valorizacion de inventario.
            'costo_total' => 0,
            'created_at' => now()->toDateTimeString(),
        ];

        // Invariante: una salida de carbon siempre viene de una carga de
        // venta. Sin el enlace el asiento no se puede rastrear.
        if (!self::kardex_tiene_carga_venta()) {
            throw new \RuntimeException(
                'Falta la columna kardex_carbon.id_carga_venta_carbon: '
                . 'aplica el script SQL del modulo de venta de carbon'
            );
        }

        $movimiento['id_carga_venta_carbon'] = $idCarga;

        KardexCarbon::insert($movimiento);
    }

    /**
     * Actualiza la cabecera de una venta de carbon.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_venta(int $id_venta_carbon, array $d): void
    {
        DB::transaction(function () use ($id_venta_carbon, $d) {
            $venta = DB::table('venta_carbon')
                ->where('id', $id_venta_carbon)
                ->lockForUpdate()
                ->first();

            if ($venta === null) {
                throw new \RuntimeException('Venta de carbón no encontrada');
            }

            $tieneCargas = DB::table('carga_venta_carbon')
                ->where('id_venta_carbon', $id_venta_carbon)
                ->exists();
            $tieneLiquidaciones = Schema::hasTable('liquidacion_venta_carbon')
                && DB::table('liquidacion_venta_carbon')
                    ->where('id_venta_carbon', $id_venta_carbon)
                    ->exists();

            if ($tieneCargas
                && array_key_exists('id_almacen_empresa_salida', $d)
                && (int) $d['id_almacen_empresa_salida'] !== (int) $venta->id_almacen_empresa_salida
            ) {
                throw new \RuntimeException(
                    'No se puede cambiar el almacén de salida porque la venta ya tiene cargas despachadas'
                );
            }

            if ($tieneLiquidaciones) {
                if (array_key_exists('id_cliente', $d)
                    && (int) $d['id_cliente'] !== (int) $venta->id_cliente
                ) {
                    throw new \RuntimeException(
                        'No se puede cambiar el cliente facturado porque la venta ya tiene liquidaciones registradas'
                    );
                }
                if (array_key_exists('porcentaje_igv', $d)
                    && abs((float) $d['porcentaje_igv'] - (float) $venta->porcentaje_igv) > 0.001
                ) {
                    throw new \RuntimeException(
                        'No se puede cambiar el porcentaje de IGV porque la venta ya tiene liquidaciones registradas'
                    );
                }
                if (array_key_exists('porcentaje_detraccion', $d)
                    && abs((float) $d['porcentaje_detraccion'] - (float) $venta->porcentaje_detraccion) > 0.001
                ) {
                    throw new \RuntimeException(
                        'No se puede cambiar el porcentaje de detracción porque la venta ya tiene liquidaciones registradas'
                    );
                }
            }

            $campos = [
                'id_empresa',
                'id_cliente',
                'id_cliente_destino',
                'id_almacen_empresa_salida',
                'id_almacen_cliente_llegada',
                'porcentaje_igv',
                'porcentaje_detraccion',
            ];
            $update = [];
            foreach ($campos as $c) {
                if (array_key_exists($c, $d) && $d[$c] !== null) {
                    $update[$c] = $d[$c];
                }
            }

            if (!empty($update)) {
                DB::table('venta_carbon')->where('id', $id_venta_carbon)->update($update);
            }
        });
    }

    /**
     * Elimina una venta de carbon si no tiene cargas ni registros dependientes.
     */
    public static function eliminar_venta(int $id_venta_carbon): void
    {
        DB::transaction(function () use ($id_venta_carbon) {
            $venta = DB::table('venta_carbon')
                ->where('id', $id_venta_carbon)
                ->lockForUpdate()
                ->first();

            if ($venta === null) {
                throw new \RuntimeException('Venta de carbón no encontrada');
            }

            $cantCargas = (int) DB::table('carga_venta_carbon')
                ->where('id_venta_carbon', $id_venta_carbon)
                ->count();
            if ($cantCargas > 0) {
                throw new \RuntimeException(
                    "No se puede eliminar la venta porque tiene {$cantCargas} carga(s) registrada(s). Elimina primero las cargas."
                );
            }

            if (Schema::hasTable('liquidacion_venta_carbon')) {
                $cantLiq = (int) DB::table('liquidacion_venta_carbon')
                    ->where('id_venta_carbon', $id_venta_carbon)
                    ->count();
                if ($cantLiq > 0) {
                    throw new \RuntimeException(
                        "No se puede eliminar la venta porque tiene {$cantLiq} liquidación(es) registrada(s). Elimina primero las liquidaciones."
                    );
                }
            }

            if (Schema::hasTable('comprobante_venta_carbon')) {
                $cantCmp = (int) DB::table('comprobante_venta_carbon')
                    ->where('id_venta_carbon', $id_venta_carbon)
                    ->count();
                if ($cantCmp > 0) {
                    throw new \RuntimeException(
                        "No se puede eliminar la venta porque tiene {$cantCmp} comprobante(s) registrado(s)."
                    );
                }
            }

            if (Schema::hasTable('pago_venta_carbon')) {
                $cantPagos = (int) DB::table('pago_venta_carbon')
                    ->where('id_venta_carbon', $id_venta_carbon)
                    ->count();
                if ($cantPagos > 0) {
                    throw new \RuntimeException(
                        "No se puede eliminar la venta porque tiene {$cantPagos} pago(s) registrado(s)."
                    );
                }
            }

            DB::table('venta_carbon')->where('id', $id_venta_carbon)->delete();
        });
    }

    /**
     * Edita una carga de venta (bloquea si ya tiene liquidacion asociada).
     * Si la carga ya tenia llegada confirmada y cambia `cantidad_toneladas`,
     * ajusta `blending_carbon.stock_actual` y `kardex_carbon` en la misma transaccion.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_carga(int $id_venta_carbon, int $id_carga_venta_carbon, array $d): void
    {
        DB::transaction(function () use ($id_venta_carbon, $id_carga_venta_carbon, $d) {
            $venta = DB::table('venta_carbon')
                ->where('id', $id_venta_carbon)
                ->first();
            if ($venta === null) {
                throw new \RuntimeException('Venta de carbón no encontrada');
            }

            $carga = DB::table('carga_venta_carbon')
                ->where('id', $id_carga_venta_carbon)
                ->where('id_venta_carbon', $id_venta_carbon)
                ->lockForUpdate()
                ->first();

            if ($carga === null) {
                throw new \RuntimeException('La carga no pertenece a la venta indicada');
            }

            if (!empty($carga->id_liquidacion_venta_carbon)) {
                throw new \RuntimeException(
                    'No se puede editar la carga porque ya está incluida en una liquidación. Elimina primero la liquidación.'
                );
            }

            $esEnCamino = $carga->estado === EstadoCargaVentaCarbon::EnCamino->value;
            $viejaCantidad = round((float) $carga->cantidad_toneladas, 4);
            $nuevaCantidad = array_key_exists('cantidad_toneladas', $d)
                ? round((float) $d['cantidad_toneladas'], 4)
                : $viejaCantidad;

            $idBlending = (int) $carga->id_blending_carbon;

            if ($esEnCamino) {
                $nuevoBlending = array_key_exists('id_blending_carbon', $d) && (int) $d['id_blending_carbon'] > 0
                    ? (int) $d['id_blending_carbon']
                    : $idBlending;

                $disponible = self::calcular_stock_disponible_blending(
                    $nuevoBlending,
                    (int) $venta->id_almacen_empresa_salida,
                    $id_carga_venta_carbon
                );
                if ($nuevaCantidad > $disponible + 0.0001) {
                    throw new \RuntimeException(
                        'Stock insuficiente en el blending seleccionado (disponible: '
                        . rtrim(rtrim(number_format($disponible, 2), '0'), '.') . ' TN)'
                    );
                }

                $update = [
                    'cantidad_toneladas' => $nuevaCantidad,
                ];
                if ($nuevoBlending !== $idBlending) {
                    $blendingRow = DB::table('blending_carbon')->where('id', $nuevoBlending)->first();
                    if ($blendingRow === null) {
                        throw new \RuntimeException('El blending seleccionado no existe');
                    }
                    $update['id_blending_carbon'] = $nuevoBlending;
                    $update['id_tipo_carbon'] = (int) $blendingRow->id_tipo_carbon;
                }
                foreach (['fecha_hora_salida', 'id_vehiculo_carbon', 'segunda_placa', 'porcentaje_ceniza'] as $campo) {
                    if (array_key_exists($campo, $d)) {
                        $update[$campo] = $d[$campo];
                    }
                }
                DB::table('carga_venta_carbon')->where('id', $id_carga_venta_carbon)->update($update);
                return;
            }

            // Carga ya confirmada: ajustar blending_carbon.stock_actual y kardex_carbon si cambia cantidad
            $delta = round($nuevaCantidad - $viejaCantidad, 4);
            if (abs($delta) > 0.0001 && $idBlending > 0) {
                $blending = DB::table('blending_carbon')
                    ->where('id', $idBlending)
                    ->lockForUpdate()
                    ->first();
                if ($blending !== null) {
                    $stockActual = (float) $blending->stock_actual;
                    if ($delta > 0 && $stockActual + 0.0001 < $delta) {
                        throw new \RuntimeException(
                            'No hay stock suficiente en el blending ' . $blending->correlativo
                            . ' para incrementar las toneladas (disponible: '
                            . rtrim(rtrim(number_format($stockActual, 2), '0'), '.') . ' TN)'
                        );
                    }
                    $nuevoStock = max(0.0, round($stockActual - $delta, 4));
                    DB::table('blending_carbon')
                        ->where('id', $idBlending)
                        ->update(['stock_actual' => $nuevoStock]);

                    if (self::kardex_tiene_carga_venta()) {
                        DB::table('kardex_carbon')
                            ->where('id_carga_venta_carbon', $id_carga_venta_carbon)
                            ->update([
                                'cantidad_movimiento' => $nuevaCantidad,
                                'stock_resultante' => $nuevoStock,
                            ]);
                    }
                }
            }

            $campos = [
                'fecha_hora_salida',
                'fecha_hora_ingreso',
                'id_vehiculo_carbon',
                'segunda_placa',
                'guia_remitente',
                'guia_transportista',
                'codigo_ticket_balanza',
                'cantidad_toneladas',
                'porcentaje_ceniza',
                'porcentaje_humedad',
                'porcentaje_azufre',
                'porcentaje_pizarra',
                'observacion',
            ];
            $update = [];
            foreach ($campos as $c) {
                if (array_key_exists($c, $d)) {
                    $update[$c] = $d[$c];
                }
            }
            if (array_key_exists('fue_aceptado', $d)) {
                $update['fue_aceptado'] = !empty($d['fue_aceptado']) ? 1 : 0;
            }
            if (!empty($update)) {
                DB::table('carga_venta_carbon')->where('id', $id_carga_venta_carbon)->update($update);
            }
        });
    }

    /**
     * Elimina una carga de venta (bloquea si ya pertenece a una liquidacion).
     * Si la llegada ya estaba confirmada, devuelve el stock al blending y elimina
     * su registro en kardex_carbon.
     */
    public static function eliminar_carga(int $id_venta_carbon, int $id_carga_venta_carbon): void
    {
        DB::transaction(function () use ($id_venta_carbon, $id_carga_venta_carbon) {
            $carga = DB::table('carga_venta_carbon')
                ->where('id', $id_carga_venta_carbon)
                ->where('id_venta_carbon', $id_venta_carbon)
                ->lockForUpdate()
                ->first();

            if ($carga === null) {
                throw new \RuntimeException('La carga no pertenece a la venta indicada');
            }

            if (!empty($carga->id_liquidacion_venta_carbon)) {
                throw new \RuntimeException(
                    'No se puede eliminar la carga porque ya está incluida en una liquidación. Elimina primero la liquidación.'
                );
            }

            $fueConfirmada = $carga->estado !== EstadoCargaVentaCarbon::EnCamino->value;
            $cantidad = round((float) $carga->cantidad_toneladas, 4);
            $idBlending = (int) $carga->id_blending_carbon;

            if ($fueConfirmada && $idBlending > 0 && $cantidad > 0) {
                $blending = DB::table('blending_carbon')
                    ->where('id', $idBlending)
                    ->lockForUpdate()
                    ->first();
                if ($blending !== null) {
                    $nuevoStock = round((float) $blending->stock_actual + $cantidad, 4);
                    DB::table('blending_carbon')
                        ->where('id', $idBlending)
                        ->update(['stock_actual' => $nuevoStock]);
                }
            }

            if (self::kardex_tiene_carga_venta()) {
                DB::table('kardex_carbon')
                    ->where('id_carga_venta_carbon', $id_carga_venta_carbon)
                    ->delete();
            }

            DB::table('carga_venta_carbon')
                ->where('id', $id_carga_venta_carbon)
                ->delete();
        });
    }

    /**
     * Traduce un porcentaje de ceniza a la calidad de carbon que le
     * corresponde segun los rangos de `calidad_carbon`.
     *
     * El catalogo es el fuente de verdad (puede tener mas filas que el enum
     * `TipoCalidadCarbon`).
     */
    public static function calidad_por_porcentaje_ceniza(float $porcentaje): ?string
    {
        if ($porcentaje <= 0) {
            return null;
        }

        $fila = DB::table('calidad_carbon')
            ->where('porcentaje_inicio_ceniza', '<=', $porcentaje)
            ->where('porcentaje_fin_ceniza', '>', $porcentaje)
            ->orderBy('porcentaje_inicio_ceniza', 'asc')
            ->first();

        return $fila !== null ? (string) $fila->nombre : null;
    }

    /**
     * Confirma la llegada de una carga al almacen del cliente.
     *
     * Aqui se cierra el ciclo del carbon: se registra la recepcion en destino,
     * el analisis de calidad, el peso confirmado, el vehiculo y se descuenta
     * el stock del blending con su asiento de Kardex.
     *
     * @param array<string, mixed> $d
     */
    public static function confirmar_llegada(int $id_venta_carbon, int $id_carga_venta_carbon, array $d): void
    {
        DB::transaction(function () use ($id_venta_carbon, $id_carga_venta_carbon, $d) {
            $carga = DB::table('carga_venta_carbon')
                ->where('id', $id_carga_venta_carbon)
                ->lockForUpdate()
                ->first();

            if ($carga === null) {
                throw new \RuntimeException('La carga no existe');
            }

            if ((int) $carga->id_venta_carbon !== $id_venta_carbon) {
                throw new \RuntimeException('La carga no pertenece a la venta indicada');
            }

            if ((int) ($carga->id_liquidacion_venta_carbon ?? 0) > 0) {
                throw new \RuntimeException(
                    'La carga ya pertenece a una liquidacion; no se puede confirmar la llegada'
                );
            }

            $venta = DB::table('venta_carbon')->where('id', $id_venta_carbon)->first();
            if ($venta === null) {
                throw new \RuntimeException('La venta no existe');
            }

            $cantidadConfirmada = round((float) $d['cantidad_toneladas'], 4);
            $idAlmacenSalida = (int) $venta->id_almacen_empresa_salida;

            $idBlending = (int) ($carga->id_blending_carbon ?? 0);
            if ($idBlending <= 0) {
                throw new \RuntimeException('La carga no tiene blending asignado');
            }

            // El stock a descontar es el del blending: se valida que alcance
            // para la cantidad confirmada.
            $disponible = self::calcular_stock_disponible_blending(
                $idBlending,
                $idAlmacenSalida,
                $id_carga_venta_carbon
            );

            if ($disponible + 0.0001 < $cantidadConfirmada) {
                throw new \RuntimeException(
                    'No hay stock suficiente del blending para confirmar la llegada (disponible: '
                    . rtrim(rtrim(number_format($disponible, 2), '0'), '.') . ' TN)'
                );
            }

            // El tipo de carbon lo hereda el blending: no se corrige al
            // confirmar la llegada (eso romperia el vinculo con el lote).
            $blending = BlendingCarbonData::get_blending($idBlending);
            $idTipoCarbon = $blending !== null
                ? (int) $blending->id_tipo_carbon
                : (int) ($carga->id_tipo_carbon ?? 0);

            $esTipoA = self::es_tipo_a($idTipoCarbon);

            $analisis = null;
            if ($esTipoA && isset($d['analisis_granulometria']) && is_array($d['analisis_granulometria'])) {
                $analisis = [
                    'mayor_a_uno' => self::normalizar_porcentaje($d['analisis_granulometria']['mayor_a_uno'] ?? null),
                    'menor_a_uno' => self::normalizar_porcentaje($d['analisis_granulometria']['menor_a_uno'] ?? null),
                    'un_medio' => self::normalizar_porcentaje($d['analisis_granulometria']['un_medio'] ?? null),
                ];
            }

            $fueAceptado = !empty($d['fue_aceptado']);

            // El % de ceniza: si al confirmar no se digita, se conserva el que
            // la carga trae del blending (no se pierde la informacion).
            $porcentajeCeniza = isset($d['porcentaje_ceniza']) && (float) $d['porcentaje_ceniza'] > 0
                ? round((float) $d['porcentaje_ceniza'], 4)
                : round((float) ($carga->porcentaje_ceniza ?? 0), 4);

            // Si la carga fue aceptada, la observacion se arma sola.
            $nombreTipo = (string) ($d['nombre_tipo_carbon'] ?? '');
            $observacion = $fueAceptado
                ? 'ACEPTADO COMO ' . $nombreTipo
                : (isset($d['observacion']) && $d['observacion'] !== '' ? (string) $d['observacion'] : null);

            // Las evidencias se acumulan: se conservan las del despacho y se
            // agregan las de la llegada.
            $evidencias = self::decode_json($carga->evidencias ?? null);
            if (!is_array($evidencias)) {
                $evidencias = [];
            }
            if (isset($d['evidencias']) && $d['evidencias'] !== null) {
                $nuevas = is_string($d['evidencias'])
                    ? self::decode_json($d['evidencias'])
                    : $d['evidencias'];
                if (is_array($nuevas)) {
                    $evidencias = array_merge($evidencias, $nuevas);
                }
            }

            $actualizacion = [
                'id_tipo_carbon' => $idTipoCarbon,
                'cantidad_toneladas' => $cantidadConfirmada,
                'fecha_hora_ingreso' => (string) $d['fecha_hora_ingreso'],
                'id_vehiculo_carbon' => isset($d['id_vehiculo_carbon']) && (int) $d['id_vehiculo_carbon'] > 0
                    ? (int) $d['id_vehiculo_carbon']
                    : $carga->id_vehiculo_carbon,
                'segunda_placa' => isset($d['segunda_placa']) && $d['segunda_placa'] !== ''
                    ? strtoupper((string) $d['segunda_placa'])
                    : $carga->segunda_placa,
                'guia_remitente' => isset($d['guia_remitente']) && $d['guia_remitente'] !== '' ? (string) $d['guia_remitente'] : null,
                'guia_transportista' => isset($d['guia_transportista']) && $d['guia_transportista'] !== '' ? (string) $d['guia_transportista'] : null,
                'codigo_ticket_balanza' => isset($d['codigo_ticket_balanza']) && $d['codigo_ticket_balanza'] !== '' ? (string) $d['codigo_ticket_balanza'] : null,
                'observacion' => $observacion,
                'porcentaje_ceniza' => $porcentajeCeniza,
                'porcentaje_humedad' => round((float) ($d['porcentaje_humedad'] ?? 0), 4),
                'porcentaje_azufre' => round((float) ($d['porcentaje_azufre'] ?? 0), 4),
                'porcentaje_pizarra' => $esTipoA ? round((float) ($d['porcentaje_pizarra'] ?? 0), 4) : 0,
                'analisis_granulometria' => $analisis !== null ? json_encode($analisis, JSON_UNESCAPED_UNICODE) : null,
                'evidencias' => empty($evidencias) ? null : json_encode($evidencias, JSON_UNESCAPED_UNICODE),
                'estado' => EstadoCargaVentaCarbon::LlegadaConfirmada->value,
            ];

            $actualizacion = array_merge(
                $actualizacion,
                self::solo_columnas_existentes(
                    ['fue_aceptado' => $fueAceptado ? 1 : 0],
                    self::columnas_carga_existentes()
                )
            );

            DB::table('carga_venta_carbon')
                ->where('id', $id_carga_venta_carbon)
                ->update($actualizacion);

            // El asiento de Kardex se escribe al confirmar la llegada y se
            // fecha con la SALIDA de la carga.
            self::afectar_stock_salida(
                idAlmacen: $idAlmacenSalida,
                idTipoCarbon: $idTipoCarbon,
                idCarga: $id_carga_venta_carbon,
                idBlending: $idBlending,
                cantidad: $cantidadConfirmada,
                fechaHoraSalida: (string) ($carga->fecha_hora_salida ?? $d['fecha_hora_ingreso']),
            );
        });
    }

    /**
     * El tipo de carbon "Tipo A" exige analisis granulometrico y % de pizarra.
     * Se resuelve por nombre porque el catalogo es editable desde el modulo
     * de tipos de carbon.
     */
    public static function es_tipo_a(int $id_tipo_carbon): bool
    {
        if ($id_tipo_carbon <= 0) {
            return false;
        }

        $nombre = DB::table('tipo_carbon')
            ->where('id', $id_tipo_carbon)
            ->value('nombre');

        return is_string($nombre) && mb_strtolower(trim($nombre)) === 'tipo a';
    }

    /**
     * Normaliza un valor de porcentaje del analisis granulometrico.
     */
    private static function normalizar_porcentaje(mixed $valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $numero = (float) $valor;
        if (!is_finite($numero)) {
            return null;
        }

        return round($numero, 4);
    }

    /**
     * Empresa vendedora por id.
     */
    public static function get_empresa(int $id_empresa): ?object
    {
        return DB::table('empresa')->where('id', $id_empresa)->first();
    }

    /**
     * Cliente por id (facturado o de destino).
     */
    public static function get_cliente(int $id_cliente): ?object
    {
        return DB::table('cliente')->where('id', $id_cliente)->first();
    }

    /**
     * Almacen de la empresa por id.
     */
    public static function get_almacen(int $id_almacen): ?object
    {
        return DB::table('almacen')->where('id', $id_almacen)->first();
    }

    /**
     * Almacen de carbon de un cliente por id.
     */
    public static function get_almacen_carbon_cliente(int $id_almacen): ?object
    {
        return DB::table('almacen_carbon_cliente')->where('id', $id_almacen)->first();
    }

    /**
     * Vehiculo de carbon por id.
     */
    public static function get_vehiculo_carbon(int $id_vehiculo_carbon): ?object
    {
        return DB::table('vehiculo_carbon')->where('id', $id_vehiculo_carbon)->first();
    }

    /**
     * Tipo de carbon por id.
     */
    public static function get_tipo_carbon(int $id_tipo_carbon): ?object
    {
        return DB::table('tipo_carbon')->where('id', $id_tipo_carbon)->first();
    }

    /**
     * Blendings despachables de un almacen.
     *
     * @return array<object>
     */
    public static function get_blendings_despachables(int $id_almacen): array
    {
        return BlendingCarbonData::get_blendings_despachables($id_almacen);
    }

    /**
     * Blending por su id.
     *
     * Vive en la capa Data de VentaCarbon para que el Service no tenga que
     * Reach dentro del modulo de Produccion de Carbon.
     */
    public static function get_blending(int $id_blending): ?object
    {
        return BlendingCarbonData::get_blending($id_blending);
    }

    /**
     * Helper para decodificar JSON sin errores.
     */
    public static function decode_json(mixed $val): mixed
    {
        if (is_array($val) || is_object($val)) {
            return $val;
        }
        if (is_string($val) && $val !== '') {
            $dec = json_decode($val, true);
            return json_last_error() === JSON_ERROR_NONE ? $dec : [];
        }
        return [];
    }
}
