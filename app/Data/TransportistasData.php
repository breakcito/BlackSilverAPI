<?php

namespace App\Data;

use App\Models\Transportista;
use App\Shared\Enums\_Generic\EstadoBase;
use Illuminate\Support\Facades\DB;

class TransportistasData
{
    /**
     * Lista transportistas activos, con filtro opcional por id.
     */
    public static function get_transportistas(
        ?int $id_transportista = null,
        ?EstadoBase $estado = EstadoBase::Activo,
    ) {
        $sql = '
            SELECT
                t.id AS id_transportista,
                t.tipo_entidad,
                t.razon_social,
                t.ruc,
                t.dni,
                t.telefono,
                t.estado,
                (
                    SELECT COUNT(*)
                    FROM cuenta_bancaria_transportista cbt
                    WHERE cbt.id_transportista = t.id
                      AND cbt.estado = :estado_cuenta
                ) AS cantidad_cuentas_bancarias
            FROM transportista t
            WHERE 1 = 1
        ';

        $params = [
            'estado_cuenta' => EstadoBase::Activo->value,
        ];

        if ($id_transportista !== null) {
            $sql .= ' AND t.id = :id_transportista';
            $params['id_transportista'] = $id_transportista;
            return DB::selectOne($sql, $params);
        }

        if ($estado !== null) {
            $sql .= ' AND t.estado = :estado';
            $params['estado'] = $estado->value;
        }

        $sql .= ' ORDER BY t.razon_social ASC';

        return DB::select($sql, $params);
    }

    public static function existe_transportista(
        string $razon_social,
        ?string $ruc,
        ?string $dni,
    ): bool {
        $q = Transportista::query();
        $q->where('razon_social', $razon_social);
        if (!empty($ruc)) {
            $q->where('ruc', $ruc);
        }
        if (!empty($dni)) {
            $q->where('dni', $dni);
        }
        return $q->exists();
    }

    public static function existe_transportista_excluir(
        string $razon_social,
        ?string $ruc,
        ?string $dni,
        int $excluir_id,
    ): bool {
        $q = Transportista::query()
            ->where('id', '!=', $excluir_id)
            ->where('estado', EstadoBase::Activo->value)
            ->where(function ($sub) use ($razon_social, $ruc, $dni) {
                $sub->where('razon_social', $razon_social);
                if (!empty($ruc)) {
                    $sub->where('ruc', $ruc);
                }
                if (!empty($dni)) {
                    $sub->where('dni', $dni);
                }
            });

        if (!empty($ruc)) {
            $q->orWhere(function ($sub) use ($ruc, $excluir_id) {
                $sub->where('id', '!=', $excluir_id)
                    ->where('estado', EstadoBase::Activo->value)
                    ->where('ruc', $ruc);
            });
        }

        return $q->exists();
    }

    public static function crear_transportista(
        string $tipo_entidad,
        string $razon_social,
        ?string $ruc,
        ?string $dni,
        ?string $telefono,
    ): int {
        return Transportista::insertGetId([
            'tipo_entidad' => $tipo_entidad,
            'razon_social' => $razon_social,
            'ruc' => $ruc ?? '',
            'dni' => $dni ?? '',
            'telefono' => $telefono ?? '',
            'estado' => EstadoBase::Activo->value,
        ]);
    }

    public static function actualizar_transportista(
        int $id_transportista,
        string $tipo_entidad,
        string $razon_social,
        ?string $ruc,
        ?string $dni,
        ?string $telefono,
    ): bool {
        return (bool) Transportista::where('id', $id_transportista)->update([
            'tipo_entidad' => $tipo_entidad,
            'razon_social' => $razon_social,
            'ruc' => $ruc ?? '',
            'dni' => $dni ?? '',
            'telefono' => $telefono ?? '',
        ]);
    }

    public static function eliminar_transportista(int $id_transportista): bool
    {
        return (bool) Transportista::where('id', $id_transportista)->update([
            'estado' => EstadoBase::Inactivo->value,
        ]);
    }
}
