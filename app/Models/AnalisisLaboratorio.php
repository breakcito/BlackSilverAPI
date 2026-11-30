<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnalisisLaboratorio extends Model
{
    protected $table = 'analisis_laboratorio';

    public $timestamps = false;

    protected $fillable = [
        'id_lote_mineral',
        'id_despacho_mineral',
        // o uno o el otro
        'id_comprobante_analisis_despacho', // si se tiene comprobante
        'id_pago_comprobante_analisis_despacho', // si se registra pago directo
        //
        'id_laboratorio',
        'id_cliente',
        'id_empleado_registro',
        //
        'asumido_por', // enum: Propio | Cliente
        'codigo_laboratorio',
        'codigo_cliente',
        'fecha_analisis',
        'evidencias',
        //
        'porcentaje_humedad',
        'ley_oro',
        'ley_plata',
        'ley_cobre',
        'ley_zinc',
        'ley_arsenico',
        'ley_hierro',
        'ley_plomo',
        //
        'costo_servicio',
        'created_at',
    ];

}
