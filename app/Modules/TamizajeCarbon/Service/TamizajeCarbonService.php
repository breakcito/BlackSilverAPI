<?php

namespace App\Modules\TamizajeCarbon\Service;

use App\Modules\TamizajeCarbon\Data\TamizajeCarbonData;
use App\Services\StockCarbonService;
use App\Shared\Enums\Carbon\TipoCalidadCarbon;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class TamizajeCarbonService
{
    private const CARPETA_EVIDENCIAS = 'evidencias-tamizaje-carbon';

    /**
     * Supervisor fijo del zarandeo. El reporte de planta lo firma siempre el
     * mismo empleado (Dember Michael), asi que el valor no se toma del
     * request: se ignora el que envien.
     */
    private const ID_EMPLEADO_SUPERVISOR = 8;

    /**
     * Sube y acumula nuevas evidencias a un zarandeo existente.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile>  $archivos
     */
    public static function subir_evidencias(int $idZarandeo, array $archivos)
    {
        $zarandeo = TamizajeCarbonData::get_tamizaje_by_id($idZarandeo);
        if ($zarandeo === null) {
            return ApiResponse::error('El zarandeo indicado no existe');
        }

        $existentes = is_array($zarandeo->evidencias ?? null) ? $zarandeo->evidencias : [];
        $nuevas = ArchivoHelper::guardarArchivos(self::CARPETA_EVIDENCIAS, $archivos);
        $todas = array_merge($existentes, $nuevas);

        TamizajeCarbonData::actualizar_evidencias($idZarandeo, $todas);

        return ApiResponse::success($todas, 'Evidencias agregadas correctamente');
    }

    /**
     * Elimina una evidencia de un zarandeo: borra el archivo físico del disco
     * y la quita del registro JSON.
     */
    public static function eliminar_evidencia(int $idZarandeo, string $pathRelativo)
    {
        $zarandeo = TamizajeCarbonData::get_tamizaje_by_id($idZarandeo);
        if ($zarandeo === null) {
            return ApiResponse::error('El zarandeo indicado no existe');
        }

        $existentes = is_array($zarandeo->evidencias ?? null) ? $zarandeo->evidencias : [];

        ArchivoHelper::eliminarArchivo($pathRelativo);

        $actualizadas = array_values(array_filter(
            $existentes,
            fn ($e) => ($e['path_relativo'] ?? '') !== $pathRelativo
        ));

        TamizajeCarbonData::actualizar_evidencias($idZarandeo, $actualizadas);

        return ApiResponse::success($actualizadas, 'Evidencia eliminada correctamente');
    }

    /**
     * Lista stock de carbón por almacén, tipo y calidad.
     * @param array<string, mixed> $opts
     */
    public static function get_stocks(array $opts = []): array
    {
        // La matriz de stock se completa antes de listar: si falta alguna
        // combinacion (almacen x tipo x calidad) se inserta con stock 0.
        StockCarbonService::asegurar_filas_stock();

        $rows = TamizajeCarbonData::get_stocks($opts);
        return ApiResponse::success($rows);
    }

    /**
     * Actualiza manualmente el peso del stock con registro de trazabilidad en cambios_log.
     */
    public static function actualizar_stock_manual(
        int $id_stock_carbon,
        float $nuevo_stock,
        int $id_empleado,
        string $nombre_empleado,
        ?string $motivo = null
    ): array {
        $stock = DB::table('stock_carbon')->where('id', $id_stock_carbon)->first();
        if ($stock === null) {
            return ApiResponse::error('Stock no encontrado');
        }

        $stockAnterior = (float) $stock->stock_actual;

        $logEntry = [
            'id_empleado' => $id_empleado,
            'nombre_empleado' => $nombre_empleado,
            'motivo' => $motivo,
            'update_at' => now()->toDateTimeString(),
            'cambios' => [
                [
                    'campo_bd' => 'stock_actual',
                    'campo' => 'Stock Actual (TM)',
                    'valor_anterior' => $stockAnterior,
                    'valor_nuevo' => $nuevo_stock,
                ],
            ],
        ];

        TamizajeCarbonData::actualizar_stock_manual($id_stock_carbon, $nuevo_stock, $logEntry);

        return ApiResponse::success(null, 'Stock de carbón actualizado correctamente');
    }

    /**
     * Lista los zarandeos realizados.
     * @param array<string, mixed> $opts
     */
    public static function get_tamizajes(array $opts = []): array
    {
        $rows = TamizajeCarbonData::get_tamizajes($opts);
        return ApiResponse::success($rows);
    }

    /**
     * Lista los grupos de cargas pendientes de zarandeo (por tipo de carbón y calidad).
     * @param array<string, mixed> $opts
     */
    public static function get_grupos_cargas(array $opts = []): array
    {
        $rows = TamizajeCarbonData::get_grupos_cargas($opts);
        return ApiResponse::success($rows);
    }

    /**
     * Actualiza un zarandeo existente.
     *
     * Revierte el movimiento de stock del zarandeo y vuelve a aplicarlo con
     * los valores nuevos (ver `TamizajeCarbonData::actualizar_zarandeo`).
     *
     * @param array<string, mixed> $payload
     */
    public static function actualizar_tamizaje(
        int $id_zarandeo,
        array $payload,
        int $id_empleado,
        ?string $nombre_empleado = null
    ): array {
        $zarandeo = TamizajeCarbonData::get_tamizaje_by_id($id_zarandeo);
        if ($zarandeo === null) {
            return ApiResponse::error('El zarandeo indicado no existe');
        }

        $calidad = isset($payload['calidad'])
            ? trim((string) $payload['calidad'])
            : (string) $zarandeo->calidad;
        if ($calidad === '' || TipoCalidadCarbon::tryFrom($calidad) === null) {
            return ApiResponse::error('La calidad indicada no es válida');
        }

        $variantes = $payload['variantes'] ?? [];
        if (empty($variantes) || !is_array($variantes)) {
            return ApiResponse::error('Debe ingresar al menos una variante extraída');
        }

        $idTipoCarbon = (int) ($payload['id_tipo_carbon'] ?? $zarandeo->id_tipo_carbon);

        $cantidadZarandeada = isset($payload['cantidad_zarandeada']) && (float) $payload['cantidad_zarandeada'] > 0
            ? (float) $payload['cantidad_zarandeada']
            : (float) $zarandeo->cantidad_zarandeada;

        if ($cantidadZarandeada <= 0) {
            return ApiResponse::error('La cantidad a zarandear debe ser mayor a cero');
        }

        // Las variantes tienen que ser tipos de carbon validos.
        $idsTiposValidos = DB::table('tipo_carbon')
            ->whereIn('id', array_map(
                fn ($v) => (int) ($v['id_tipo_variante'] ?? 0),
                $variantes
            ))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $variantesCalculo = [];
        $cantidadExtraidaTotal = 0.0;
        $sumaPorcentajes = 0.0;
        $idsVariantes = [];

        foreach ($variantes as $v) {
            $idTipoVariante = (int) ($v['id_tipo_variante'] ?? 0);
            if ($idTipoVariante <= 0) {
                continue;
            }
            if (!in_array($idTipoVariante, $idsTiposValidos, true)) {
                return ApiResponse::error('Alguna de las variantes indicadas no es un tipo de carbón válido');
            }
            if (isset($idsVariantes[$idTipoVariante])) {
                return ApiResponse::error('No se puede registrar dos veces la misma variante');
            }
            $idsVariantes[$idTipoVariante] = true;

            $porcentaje = (float) ($v['porcentaje_extraccion'] ?? 0);
            $sumaPorcentajes += $porcentaje;

            $cantidadExtraida = round($cantidadZarandeada * $porcentaje / 100, 4);
            $cantidadExtraidaTotal += $cantidadExtraida;

            $variantesCalculo[] = [
                'id_tipo_variante' => $idTipoVariante,
                'porcentaje_extraccion' => $porcentaje,
                'cantidad_extraida' => $cantidadExtraida,
            ];
        }

        if (empty($variantesCalculo)) {
            return ApiResponse::error('Debe ingresar al menos una variante extraída');
        }

        if (round($sumaPorcentajes, 4) > 100.0001) {
            return ApiResponse::error(
                'La suma de los porcentajes de extracción no puede superar el 100% (actual: '
                . rtrim(rtrim(number_format($sumaPorcentajes, 2), '0'), '.') . '%)'
            );
        }

        if ($cantidadExtraidaTotal <= 0) {
            return ApiResponse::error('El total extraído debe ser mayor a cero');
        }

        try {
            TamizajeCarbonData::actualizar_zarandeo($id_zarandeo, [
                'id_tipo_carbon' => $idTipoCarbon,
                'calidad' => $calidad,
                'cantidad_zarandeada' => $cantidadZarandeada,
                'fecha_hora_zarandeo' => (string) ($payload['fecha_hora_zarandeo'] ?? $zarandeo->fecha_hora_zarandeo),
                'variantes' => $variantesCalculo,
                'id_empleado_editor' => $id_empleado,
                'nombre_empleado' => $nombre_empleado,
            ]);
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        $actualizado = TamizajeCarbonData::get_tamizaje_by_id($id_zarandeo);

        return ApiResponse::success(
            $actualizado ?? ['id_zarandeo_carbon' => $id_zarandeo],
            'Zarandeo actualizado y stock recalculado'
        );
    }

    /**
     * Elimina un zarandeo, revierte el stock de sus variantes/tipo origen y libera las cargas.
     */
    public static function eliminar_tamizaje(int $id_zarandeo): array
    {
        try {
            TamizajeCarbonData::eliminar_zarandeo($id_zarandeo);

            return ApiResponse::success(null, 'Zarandeo eliminado y stock revertido correctamente');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * Registra un nuevo zarandeo de carbón.
     * @param array<string, mixed> $payload
     * @param array<int, UploadedFile> $archivos
     */
    public static function registrar_tamizaje(array $payload, int $id_empleado, array $archivos = []): array
    {
        $idAlmacen = isset($payload['id_almacen']) && (int) $payload['id_almacen'] > 0
            ? (int) $payload['id_almacen']
            : null;

        // Si no viene almacén, auto-elegir el primer almacén de la empresa
        if ($idAlmacen === null) {
            $primerAlmacen = DB::table('almacen')->orderBy('id', 'asc')->first();
            if ($primerAlmacen === null) {
                return ApiResponse::error('No hay almacenes registrados en el sistema');
            }
            $idAlmacen = (int) $primerAlmacen->id;
        }

        $variantes = $payload['variantes'] ?? [];
        if (empty($variantes) || !is_array($variantes)) {
            return ApiResponse::error('Debe ingresar al menos una variante extraída');
        }

        $calidad = isset($payload['calidad']) ? trim((string) $payload['calidad']) : '';
        if ($calidad === '') {
            return ApiResponse::error('Debe indicar la calidad del carbón a zarandear');
        }
        if (TipoCalidadCarbon::tryFrom($calidad) === null) {
            return ApiResponse::error('La calidad indicada no es válida');
        }

        $idCargas = array_values(array_unique(array_map('intval', (array) ($payload['id_cargas'] ?? []))));
        $idCargas = array_values(array_filter($idCargas, fn ($id) => $id > 0));

        // --- Validación del grupo de cargas ---
        // La asignacion definitiva se hace bloqueada dentro de la transaccion
        // (Data); aqui solo se valida que el grupo sea coherente.
        $cantidadGrupo = 0.0;
        if (!empty($idCargas)) {
            $cargas = DB::table('carga_compra_carbon')
                ->whereIn('id', $idCargas)
                ->get();

            if ($cargas->count() !== count($idCargas)) {
                return ApiResponse::error('Alguna de las cargas seleccionadas ya no existe');
            }

            foreach ($cargas as $carga) {
                if ($carga->id_zarandeo_carbon !== null) {
                    return ApiResponse::error('Alguna de las cargas seleccionadas ya fue zarandeada');
                }
                if ((int) $carga->sera_zarandeado !== 1) {
                    return ApiResponse::error(
                        'Alguna de las cargas seleccionadas esta marcada como "no se zarandea" en su orden de compra'
                    );
                }
                if ((int) $carga->id_almacen_empresa_llegada !== $idAlmacen) {
                    return ApiResponse::error('Las cargas seleccionadas pertenecen a distintos almacenes');
                }
                if ((int) $carga->id_tipo_carbon !== (int) $payload['id_tipo_carbon']) {
                    return ApiResponse::error('Las cargas seleccionadas son de distintos tipos de carbón');
                }
                if ((string) $carga->calidad !== $calidad) {
                    return ApiResponse::error('Las cargas seleccionadas son de distintas calidades');
                }
                $cantidadGrupo += (float) $carga->cantidad;
            }
        }

        // --- Cantidad a zarandear ---
        $cantidadZarandeada = isset($payload['cantidad_zarandeada']) && (float) $payload['cantidad_zarandeada'] > 0
            ? (float) $payload['cantidad_zarandeada']
            : $cantidadGrupo;

        if ($cantidadZarandeada <= 0) {
            return ApiResponse::error('La cantidad a zarandear debe ser mayor a cero');
        }

        if (!empty($idCargas) && $cantidadZarandeada > round($cantidadGrupo, 4)) {
            return ApiResponse::error(
                'La cantidad a zarandear no puede superar el total del grupo de cargas ('
                . rtrim(rtrim(number_format($cantidadGrupo, 2), '0'), '.') . ' TN)'
            );
        }

        // --- Cálculo de extracciones por variante ---
        $variantesCalculo = [];
        $cantidadExtraidaTotal = 0.0;
        $sumaPorcentajes = 0.0;
        $idsVariantes = [];

        // Los tipos de variante se validan contra el catalogo: el zarandeo
        // puede declarar cualquier tipo de carbon como variante, pero el id
        // debe existir.
        $idsTiposValidos = DB::table('tipo_carbon')
            ->whereIn('id', array_map(
                fn ($v) => (int) ($v['id_tipo_variante'] ?? 0),
                is_array($variantes) ? $variantes : []
            ))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($variantes as $v) {
            $idTipoVariante = (int) ($v['id_tipo_variante'] ?? 0);
            if ($idTipoVariante <= 0) {
                continue;
            }
            if (!in_array($idTipoVariante, $idsTiposValidos, true)) {
                return ApiResponse::error('Alguna de las variantes indicadas no es un tipo de carbón válido');
            }
            if (isset($idsVariantes[$idTipoVariante])) {
                return ApiResponse::error('No se puede registrar dos veces la misma variante');
            }
            $idsVariantes[$idTipoVariante] = true;

            $porcentaje = (float) ($v['porcentaje_extraccion'] ?? 0);
            $sumaPorcentajes += $porcentaje;
            $cantidadExtraida = round($cantidadZarandeada * $porcentaje / 100, 4);
            $cantidadExtraidaTotal += $cantidadExtraida;

            $variantesCalculo[] = [
                'id_tipo_variante' => $idTipoVariante,
                'porcentaje_extraccion' => $porcentaje,
                'cantidad_extraida' => $cantidadExtraida,
            ];
        }

        if (empty($variantesCalculo)) {
            return ApiResponse::error('Debe ingresar al menos una variante extraída');
        }

        if (round($sumaPorcentajes, 4) > 100.0001) {
            return ApiResponse::error(
                'La suma de los porcentajes de extracción no puede superar el 100% (actual: '
                . rtrim(rtrim(number_format($sumaPorcentajes, 2), '0'), '.') . '%)'
            );
        }

        if ($cantidadExtraidaTotal <= 0) {
            return ApiResponse::error('El total extraído debe ser mayor a cero');
        }

        // --- Stock disponible del tipo de carbón zarandeado ---
        $stockDisponible = TamizajeCarbonData::get_stock_disponible(
            idAlmacen: $idAlmacen,
            idTipoCarbon: (int) $payload['id_tipo_carbon'],
            calidad: $calidad
        );

        // if ($stockDisponible + 0.0001 < $cantidadZarandeada) {
        //     return ApiResponse::error(
        //         'No hay stock suficiente de la calidad seleccionada para zarandear '
        //         . rtrim(rtrim(number_format($cantidadZarandeada, 2), '0'), '.') . ' TN (disponible: '
        //         . rtrim(rtrim(number_format($stockDisponible, 2), '0'), '.') . ' TN)'
        //     );
        // }

        // if ($stockDisponible + 0.0001 < $cantidadExtraidaTotal) {
        //     return ApiResponse::error(
        //         'El total extraído supera el stock disponible (disponible: '
        //         . rtrim(rtrim(number_format($stockDisponible, 2), '0'), '.') . ' TN)'
        //     );
        // }

        $evidencias = [];
        if (!empty($archivos)) {
            $evidencias = ArchivoHelper::guardarArchivos(self::CARPETA_EVIDENCIAS, $archivos);
        }

        try {
            $idTamizaje = TamizajeCarbonData::registrar_tamizaje([
                'id_almacen' => $idAlmacen,
                'id_empleado_registro' => $id_empleado,
                'id_empleado_supervisor' => self::ID_EMPLEADO_SUPERVISOR,
                'id_tipo_carbon' => (int) $payload['id_tipo_carbon'],
                'calidad' => $calidad,
                'cantidad_zarandeada' => $cantidadZarandeada,
                'es_rezarandeo' => empty($idCargas),
                'id_cargas' => $idCargas,
                'fecha_hora_zarandeo' => (string) ($payload['fecha_hora_zarandeo'] ?? now()->toDateTimeString()),
                'evidencias' => $evidencias,
                'variantes' => $variantesCalculo,
            ]);

            $tamizajeCreado = TamizajeCarbonData::get_tamizaje_by_id($idTamizaje);

            return ApiResponse::success(
                $tamizajeCreado ?? ['id_zarandeo_carbon' => $idTamizaje],
                'Zarandeo de carbón registrado y stock actualizado satisfactoriamente'
            );
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }
    }
}
