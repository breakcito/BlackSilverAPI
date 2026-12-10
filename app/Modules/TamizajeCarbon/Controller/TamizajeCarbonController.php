<?php

namespace App\Modules\TamizajeCarbon\Controller;

use App\Modules\TamizajeCarbon\Service\GastoProduccionCarbonService;
use App\Modules\TamizajeCarbon\Service\GrupoGastosService;
use App\Modules\TamizajeCarbon\Service\TamizajeCarbonService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TamizajeCarbonController
{
    /**
     * Sube y acumula nuevas evidencias a un zarandeo existente.
     */
    public function subir_evidencias(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_zarandeo_carbon' => 'required|integer|min:1',
            'evidencias' => 'required|array|min:1',
            'evidencias.*' => 'file|max:10240',
        ], [
            'id_zarandeo_carbon.required' => 'El zarandeo es requerido',
            'evidencias.required' => 'Debe adjuntar al menos un archivo',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        $idZarandeo = (int) $request->input('id_zarandeo_carbon');
        $archivos = $request->file('evidencias', []);

        try {
            return response()->json(TamizajeCarbonService::subir_evidencias($idZarandeo, $archivos));
        } catch (\Exception $e) {
            return response()->json(ApiResponse::error('Error al subir evidencias: ' . $e->getMessage()), 500);
        }
    }

    /**
     * Elimina una evidencia de un zarandeo por su path_relativo.
     */
    public function eliminar_evidencia(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_zarandeo_carbon' => 'required|integer|min:1',
            'path_relativo' => 'required|string',
        ], [
            'id_zarandeo_carbon.required' => 'El zarandeo es requerido',
            'path_relativo.required' => 'La ruta del archivo es requerida',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        $idZarandeo = (int) $request->input('id_zarandeo_carbon');
        $pathRelativo = (string) $request->input('path_relativo');

        return response()->json(TamizajeCarbonService::eliminar_evidencia($idZarandeo, $pathRelativo));
    }

    public function get_stocks(Request $request): JsonResponse
    {
        $opts = [
            'id_almacen' => $request->query('id_almacen'),
            'id_tipo_carbon' => $request->query('id_tipo_carbon'),
            'calidad' => $request->query('calidad'),
            'filtros' => $request->query('filtros'),
        ];

        return response()->json(TamizajeCarbonService::get_stocks($opts));
    }

    public function actualizar_stock(Request $request, int $id_stock_carbon): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = (int) ($authUser->id_empleado ?? 0);
        $nombreEmpleado = trim(($authUser->nombre ?? '') . ' ' . ($authUser->apellido ?? ''));

        if ($idEmpleado <= 0) {
            return response()->json(ApiResponse::error('No se pudo identificar al empleado'), 422);
        }

        $validator = Validator::make($request->all(), [
            'stock_actual' => 'required|numeric|min:0',
            'motivo' => 'nullable|string|max:255',
        ], [
            'stock_actual.required' => 'El stock actual es obligatorio',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        return response()->json(
            TamizajeCarbonService::actualizar_stock_manual(
                $id_stock_carbon,
                (float) $request->input('stock_actual'),
                $idEmpleado,
                $nombreEmpleado,
                $request->input('motivo') ? (string) $request->input('motivo') : null
            )
        );
    }

    public function get_tamizajes(Request $request): JsonResponse
    {
        $opts = [
            'id_almacen' => $request->query('id_almacen'),
            'mes' => $request->query('mes'),
            'anio' => $request->query('anio'),
            'filtros' => $request->query('filtros'),
        ];

        return response()->json(TamizajeCarbonService::get_tamizajes($opts));
    }

    /**
     * Grupos de cargas pendientes de zarandeo (por almacén, tipo de carbón y calidad).
     */
    public function get_grupos_cargas(Request $request): JsonResponse
    {
        $opts = [
            'id_almacen' => $request->query('id_almacen'),
            'id_tipo_carbon' => $request->query('id_tipo_carbon'),
        ];

        return response()->json(TamizajeCarbonService::get_grupos_cargas($opts));
    }

    public function registrar_tamizaje(Request $request): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = (int) ($authUser->id_empleado ?? 0);
        if ($idEmpleado <= 0) {
            return response()->json(ApiResponse::error('No se pudo identificar al empleado'), 422);
        }

        $variantesRaw = $request->input('variantes');
        if (is_string($variantesRaw)) {
            $decoded = json_decode($variantesRaw, true);
            if (is_array($decoded)) {
                $request->merge(['variantes' => $decoded]);
            }
        }
        $idCargasRaw = $request->input('id_cargas');
        if (is_string($idCargasRaw)) {
            $decoded = json_decode($idCargasRaw, true);
            if (is_array($decoded)) {
                $request->merge(['id_cargas' => $decoded]);
            }
        }
        if ($request->has('es_rezarandeo')) {
            $request->merge(['es_rezarandeo' => $request->boolean('es_rezarandeo')]);
        }

        $validator = Validator::make($request->all(), [
            'id_almacen' => 'nullable|integer|min:1',
            'id_tipo_carbon' => 'required|integer|min:1',
            'calidad' => 'required|string|max:32',
            'id_cargas' => 'nullable|array',
            'id_cargas.*' => 'integer|min:1',
            'cantidad_zarandeada' => 'nullable|numeric|min:0',
            'es_rezarandeo' => 'nullable|boolean',
            'fecha_hora_zarandeo' => 'required|string',
            'variantes' => 'required|array|min:1',
            'variantes.*.id_tipo_variante' => 'required|integer|min:1',
            'variantes.*.porcentaje_extraccion' => 'required|numeric|min:0|max:100',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
        ], [
            'id_tipo_carbon.required' => 'El tipo de carbón a zarandear es requerido',
            'calidad.required' => 'La calidad del carbón es requerida',
            'fecha_hora_zarandeo.required' => 'La fecha y hora del zarandeo son requeridas',
            'variantes.required' => 'Debe registrar al menos una variante extraída',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        /** @var array<int, \Illuminate\Http\UploadedFile> $archivos */
        $archivos = $request->file('evidencias', []);
        $archivos = is_array($archivos) ? $archivos : [];

        return response()->json(
            TamizajeCarbonService::registrar_tamizaje(
                $request->all(),
                $idEmpleado,
                $archivos
            )
        );
    }

    /**
     * Edita un zarandeo: revierte el movimiento de stock anterior y vuelve a
     * aplicarlo con los valores nuevos.
     */
    public function actualizar_tamizaje(Request $request, int $id_zarandeo_carbon): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = (int) ($authUser->id_empleado ?? 0);
        if ($idEmpleado <= 0) {
            return response()->json(ApiResponse::error('No se pudo identificar al empleado'), 422);
        }
        $nombreEmpleado = trim(($authUser->nombre ?? '') . ' ' . ($authUser->apellido ?? ''));

        $variantesRaw = $request->input('variantes');
        if (is_string($variantesRaw)) {
            $decoded = json_decode($variantesRaw, true);
            if (is_array($decoded)) {
                $request->merge(['variantes' => $decoded]);
            }
        }

        $validator = Validator::make($request->all(), [
            'id_tipo_carbon' => 'nullable|integer|min:1',
            'calidad' => 'nullable|string|max:32',
            'cantidad_zarandeada' => 'nullable|numeric|min:0',
            'fecha_hora_zarandeo' => 'nullable|string|max:30',
            'variantes' => 'required|array|min:1',
            'variantes.*.id_tipo_variante' => 'required|integer|min:1',
            'variantes.*.porcentaje_extraccion' => 'required|numeric|min:0|max:100',
        ], [
            'variantes.required' => 'Debe registrar al menos una variante extraída',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        return response()->json(
            TamizajeCarbonService::actualizar_tamizaje(
                $id_zarandeo_carbon,
                $request->all(),
                $idEmpleado,
                $nombreEmpleado !== '' ? $nombreEmpleado : null,
            )
        );
    }

    /**
     * Elimina un zarandeo y revierte su efecto en stock_carbon y carga_compra_carbon.
     */
    public function eliminar_tamizaje(int $id_zarandeo_carbon): JsonResponse
    {
        return response()->json(
            TamizajeCarbonService::eliminar_tamizaje($id_zarandeo_carbon)
        );
    }

    /**
     * Lista los gastos de producción de un grupo.
     */
    public function get_gastos_grupo(int $id_grupo_gastos): JsonResponse
    {
        return response()->json(
            GastoProduccionCarbonService::get_gastos_grupo($id_grupo_gastos)
        );
    }

    /**
     * Grupos de gastos de un tipo de operacion con sus totales.
     *
     * `mes` y `anio` acotan el listado al periodo que se esta viendo: sin
     * ellos devuelve todos los grupos del tipo indicado.
     */
    public function get_grupos_gastos(Request $request): JsonResponse
    {
        $tipo = (string) $request->query('tipo', 'zarandeo');
        if (!in_array($tipo, ['zarandeo', 'blending'], true)) {
            return response()->json(ApiResponse::error('El tipo debe ser zarandeo o blending'), 422);
        }

        return response()->json(GrupoGastosService::get_grupos(
            tipo: $tipo,
            mes: (int) $request->query('mes'),
            anio: (int) $request->query('anio'),
        ));
    }

    /**
     * Crea un grupo de gastos y le asigna las operaciones indicadas.
     */
    public function crear_grupo_gastos(Request $request): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = (int) ($authUser->id_empleado ?? 0);
        if ($idEmpleado <= 0) {
            return response()->json(ApiResponse::error('No se pudo identificar al empleado'), 422);
        }

        $idsRaw = $request->input('ids_miembros');
        if (is_string($idsRaw)) {
            $idsRaw = json_decode($idsRaw, true);
        }

        $validator = Validator::make($request->all(), [
            'tipo' => 'required|in:zarandeo,blending',
            'ids_miembros' => 'required|array|min:1',
            'ids_miembros.*' => 'integer|min:1',
        ], [
            'tipo.required' => 'Indique si el grupo es de zarandeo o de blending',
            'ids_miembros.required' => 'Seleccione al menos una operacion para agrupar',
            'ids_miembros.min' => 'Seleccione al menos una operacion para agrupar',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        return response()->json(
            GrupoGastosService::crear_grupo(
                tipo: (string) $request->input('tipo'),
                ids_miembros: is_array($idsRaw) ? $idsRaw : [],
                id_empleado: $idEmpleado,
            )
        );
    }

    /**
     * Elimina un grupo de gastos junto con sus zarandeos/blendings y gastos asociados.
     */
    public function eliminar_grupo_gastos(int $id_grupo_gastos): JsonResponse
    {
        return response()->json(
            GrupoGastosService::eliminar_grupo($id_grupo_gastos)
        );
    }

    /**
     * Registra un gasto de producción en un grupo.
     */
    public function registrar_gasto(Request $request): JsonResponse
    {        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = (int) ($authUser->id_empleado ?? 0);
        if ($idEmpleado <= 0) {
            return response()->json(ApiResponse::error('No se pudo identificar al empleado'), 422);
        }

        $validator = Validator::make($request->all(), [
            'id_grupo_gastos' => 'nullable|integer|min:1',
            'id_zarandeo_carbon' => 'nullable|integer|min:1',
            'id_blending_carbon' => 'nullable|integer|min:1',
            'gasto' => 'required|string|max:32',
            'otro_gasto' => 'nullable|string|max:256',
            'id_proveedor' => 'nullable|integer|min:1',
            'descripcion' => 'nullable|string|max:512',
            'fecha' => 'required|date',
            'numero_reporte' => 'nullable|string|max:64',
            'hora_inicio' => 'nullable|date_format:H:i',
            'hora_fin' => 'nullable|date_format:H:i',
            'cantidad' => 'required|numeric|min:0.01',
            'precio_unitario' => 'required|numeric|min:0',
        ], [
            'gasto.required' => 'El tipo de gasto es obligatorio',
            'fecha.required' => 'La fecha del gasto es obligatoria',
            'cantidad.required' => 'La cantidad del gasto es obligatoria',
            'cantidad.min' => 'La cantidad debe ser mayor a cero',
            'precio_unitario.required' => 'El precio unitario es obligatorio',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        return response()->json(
            GastoProduccionCarbonService::registrar_gasto($request->all(), $idEmpleado)
        );
    }

    /**
     * Actualiza un gasto de produccion existente.
     */
    public function actualizar_gasto(Request $request, int $id_gasto): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'gasto' => 'required|string|max:32',
            'otro_gasto' => 'nullable|string|max:256',
            'id_proveedor' => 'nullable|integer|min:1',
            'descripcion' => 'nullable|string|max:512',
            'fecha' => 'required|date',
            'numero_reporte' => 'nullable|string|max:64',
            'hora_inicio' => 'nullable|date_format:H:i',
            'hora_fin' => 'nullable|date_format:H:i',
            'cantidad' => 'required|numeric|min:0.01',
            'precio_unitario' => 'required|numeric|min:0',
        ], [
            'gasto.required' => 'El tipo de gasto es obligatorio',
            'fecha.required' => 'La fecha del gasto es obligatoria',
            'cantidad.required' => 'La cantidad del gasto es obligatoria',
            'cantidad.min' => 'La cantidad debe ser mayor a cero',
            'precio_unitario.required' => 'El precio unitario es obligatorio',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        return response()->json(
            GastoProduccionCarbonService::actualizar_gasto($id_gasto, $request->all())
        );
    }

    /**
     * Elimina un gasto de produccion existente.
     */
    public function eliminar_gasto(int $id_gasto): JsonResponse
    {
        return response()->json(
            GastoProduccionCarbonService::eliminar_gasto($id_gasto)
        );
    }

    /**
     * Gastos de producción de un grupo, listos para exportar.
     */
    public function get_gastos_exportar_grupo(int $id_grupo_gastos): JsonResponse
    {
        return response()->json(
            GastoProduccionCarbonService::get_gastos_exportar(
                id_grupo_gastos: $id_grupo_gastos
            )
        );
    }

    /**
     * Gastos de producción de un rango de fechas, listos para exportar.
     *
     * El rango se aplica sobre la fecha inicio de la operacion agrupada. El
     * parametro `tipo` acota a una sola vista: "blending" o "zarandeo" (sin
     * el, trae de los dos).
     */
    public function get_gastos_exportar_rango(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date|after_or_equal:fecha_inicio',
            'tipo' => 'nullable|in:blending,zarandeo',
        ], [
            'fecha_fin.after_or_equal' => 'La fecha final no puede ser anterior a la inicial',
            'tipo.in' => 'El tipo debe ser blending o zarandeo',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        return response()->json(
            GastoProduccionCarbonService::get_gastos_exportar(
                fecha_inicio: isset($v['fecha_inicio']) ? (string) $v['fecha_inicio'] : null,
                fecha_fin: isset($v['fecha_fin']) ? (string) $v['fecha_fin'] : null,
                tipo: isset($v['tipo']) ? (string) $v['tipo'] : null
            )
        );
    }

    /**
     * Confirma el pago de un gasto de producción.
     */
    public function confirmar_pago_gasto(Request $request, int $id_gasto): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'fecha_pago' => 'required|date',
            'medio_pago' => 'required|in:Efectivo,Transferencia,Yape',
        ], [
            'fecha_pago.required' => 'La fecha de pago es obligatoria',
            'medio_pago.required' => 'El medio de pago es obligatorio',
            'medio_pago.in' => 'El medio de pago debe ser Efectivo, Transferencia o Yape',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        return response()->json(
            GastoProduccionCarbonService::confirmar_pago_gasto(
                $id_gasto,
                (string) $request->input('fecha_pago'),
                (string) $request->input('medio_pago')
            )
        );
    }
}
