<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComprobanteMoliendaDespacho extends Model
{
    protected $table = 'comprobante_molienda_despacho';

    public $timestamps = false;

    protected $fillable = [
        'id_despacho_mineral',
        'id_empleado_registro',
        'codigo_comprobante',
        'fecha_emision',
        'con_detraccion',
        'porcentaje_detraccion', // 12%
        'porcentaje_igv',
        'cantidad_toneladas', // peso neto del ticket de balanza
        'precio_por_tonelada',
        'es_autodetraible',
        'subtotal',
        'igv',
        'total',
        'monto_detraccion',
        'neto_a_pagar',
        'avance_detraccion',
        'avance_neto',
        'evidencias',
        'created_at',
        'estado',
    ];

}
