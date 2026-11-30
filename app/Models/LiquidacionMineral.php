<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LiquidacionMineral extends Model
{
    protected $table = 'liquidacion_mineral';

    public $timestamps = false;

    protected $fillable = [
        'id_despacho_mineral',
        'id_cliente',
        'id_empleado_registro',
        //
        'codigo_liquidacion',
        'fecha_liquidacion',
        'fecha_fijacion', // fecha en la que se fija el precio del valor internacional
        'porcentaje_igv',
        'porcentaje_detraccion',
        //
        'peso_humedo', // se saca del peso neto del ticket de balanza
        'porcentaje_humedad',
        'peso_seco', // se calcula segun el peso humedo y el porcentaje en humedad
        'merma', // en porcentaje
        'peso_seco_neto', // se calcula segun el peso seco y el porcentaje de la merma
        //
        'total_pagables', // suma de pagables
        'total_deducciones',
        'valor_por_tonelada', // total pagables - total de deducciones
        //
        'subtotal', // valor por tonelada * peso_seco_neto
        'igv',
        'total',
        'detraccion',
        'neto',
        //
        'observaciones',
        'created_at',
        'estado', // enum: Borrador | Aprobada | Pagada
    ];

}
