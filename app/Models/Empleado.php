<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Empleado extends Model
{
    protected $table = 'empleado';

    public $timestamps = false;

    protected $fillable = [
        'id_cargo',
        'id_contrato_vigente',
        'id_mina',
        'id_empresa',
        'qr_token',
        'nombre',
        'apellido',
        'dni',
        'genero',
        'ruc',
        'carnet_extranjeria',
        'pasaporte',
        'fecha_nacimiento',
        'con_contrato',
        'direccion',
        'telefono',
        'email',
        'url_foto',
        'es_contratista',
        'estado',
    ];


}
