<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DetalleLiquidacionMineral extends Model
{
    protected $table = 'detalle_liquidacion_mineral';

    public $timestamps = false;

    protected $fillable = [
        'id_liquidacion_mineral',
        //
        'elemento_quimico', // Oro | Plata | Cobre | Zinc | Arsenico | Hierro | Plomo
        //
        'ley_elemento',
        'unidad_medida', // Gramos | Onzas | Porcentaje
        //
        'precio',
        'unidad_medida_precio', // Tonelalas | Onzas
        //
        'pagable', // varia segun las unidades de medida, por 
        // ejemplo, si la ley es 346g/t y el precio es 57.71US/oz 
        // entonces el valor seria 57.71*(346/31.1035)
    ];
}
