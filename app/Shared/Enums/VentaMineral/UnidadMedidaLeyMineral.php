<?php

namespace App\Shared\Enums\VentaMineral;

/**
 * Unidad de medida de la ley de un elemento quimico en una liquidacion.
 */
enum UnidadMedidaLeyMineral: string
{
    case Gramos = 'Gramos';
    case Onzas = 'Onzas';
    case Porcentaje = 'Porcentaje';

    /**
     * Valores permitidos, para usarlos en reglas de validacion.
     * @return array<int, string>
     */
    public static function valores(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
