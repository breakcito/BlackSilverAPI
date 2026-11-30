<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Marcaje extends Model
{
    protected $table = 'marcaje';

    public $timestamps = false;

    protected $primaryKey = 'id';

    protected $fillable = [
        'id_asistencia',
        'id_empleado',
        'id_programacion_horario',
        'id_empleado_registro',
        'tipo_marcaje',
        'fecha_hora',
        'evidencias',
        'es_manual',
        'qr_leido',
        'proceso_confirmado',
        'created_at',
    ];

}
