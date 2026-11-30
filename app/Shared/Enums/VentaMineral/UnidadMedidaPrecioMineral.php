<?php

namespace App\Shared\Enums\VentaMineral;

/**
 * Unidad de medida del precio internacional en una liquidacion.
 */
enum UnidadMedidaPrecioMineral: string
{
    case Toneladas = 'Toneladas';
    case Onzas = 'Onzas';

    /**
     * Valores permitidos, para usarlos en reglas de validacion.
     * @return array<int, string>
     */
    public static function valores(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
