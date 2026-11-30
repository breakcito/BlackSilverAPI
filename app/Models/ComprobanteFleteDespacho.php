<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComprobanteFleteDespacho extends Model
{
    protected $table = 'comprobante_flete_despacho';

    public $timestamps = false;

    protected $fillable = [
        'id_despacho_mineral',
        'id_transportista_mineral',
        'id_empleado_registro',
        'codigo_comprobante',
        'fecha_emision',
        //
        'toneladas_cobradas',
        'moneda', // enum: Soles / Dólares
        'tipo_cambio', // 1 cuando la moneda es Soles
        'precio_por_tonelada',
        //
        'con_detraccion', // bool
        'es_autodetraible',
        'porcentaje_detraccion', // 4%
        'porcentaje_igv',
        'subtotal',
        'igv',
        'total',
        'monto_detraccion',
        'monto_detraccion_soles',
        'neto_a_pagar',
        'avance_detraccion',
        'avance_neto',
        'evidencias',
        'created_at',
        'estado', // enum: Pendiente de Pago / En proceso de Pago / Pagado
    ];

}
