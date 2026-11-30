<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComprobanteLiquidacionDespacho extends Model
{
    protected $table = 'comprobante_liquidacion_despacho';

    public $timestamps = false;

    protected $fillable = [
        'id_despacho_mineral',
        'id_liquidacion_mineral',
        'id_empleado_registro',
        'codigo_comprobante',
        'fecha_emision',
        'tipo_cambio', // 1 por defecto: el comprobante es en dolares
        'con_detraccion', // bool
        'es_autodetraible',
        'porcentaje_detraccion', // 12%
        'porcentaje_igv',
        'subtotal',
        'igv',
        'total',
        'monto_detraccion',
        'monto_detraccion_soles', // monto_detraccion x tipo_cambio
        'neto_a_pagar',
        'avance_detraccion',
        'avance_neto',
        'evidencias',
        'created_at',
        'estado',
    ];

}
