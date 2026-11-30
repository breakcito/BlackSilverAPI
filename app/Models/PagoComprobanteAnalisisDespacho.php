<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PagoComprobanteAnalisisDespacho extends Model
{
    protected $table = 'pago_comprobante_analisis_despacho';

    public $timestamps = false;

    protected $fillable = [
        'id_comprobante_analisis_despacho',
        'id_cuenta_bancaria_empresa',
        'id_empleado_registro',
        'medio_pago', // enum: Transferencia | Depósito | Efectivo
        'numero_operacion', // Obligatorio si es transferencia o deposito
        'fecha_hora_pago',
        'es_para_detraccion',
        'es_pago_directo',
        'observacion',
        'evidencias',
        'monto_pagado',
        'created_at',
    ];

}
