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
        'elemento_quimico', // enum: Oro | Plata | Cobre | Zinc | Arsenico | Hierro | Plomo
        'fecha_liquidacion',
        //
        'peso_humedo',
        'tara',
        'porcentaje_humedad',
        'peso_seco',
        'merma',
        'peso_neto',
        //
        'ley_elemento', // en oz
        'porcentaje_recuperacion',
        'total_deducciones',
        //
        'valor_por_tonelada',
        //
        'porcentaje_igv',
        'porcentaje_detraccion',
        'subtotal',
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
