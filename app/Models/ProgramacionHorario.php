<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProgramacionHorario extends Model
{
    protected $table = 'programacion_horario';

    public $timestamps = false;

    protected $primaryKey = 'id';

    protected $fillable = [
        'id_empleado',
        'id_contrato_trabajo',
        'id_turno_laboral',
        'id_oficina',
        'id_almacen',
        'id_labor',
        'fecha_inicio',
        'por_tiempo_indefinido',
        'fecha_fin',
        'dias_laborables',
        'estado',
        // Snapshots del contrato al momento del INSERT.
        // Se copian desde contrato_trabajo y NO se actualizan cuando cambia el contrato.
        'tipo_contrato',
        'sueldo_base',
        'sueldo_real',
        'sueldo_diario',
    ];

}
