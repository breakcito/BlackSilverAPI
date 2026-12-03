<?php

namespace App\Shared\Helpers;

/**
 * Calculos del modulo de venta de mineral.
 *
 * Concentra las reglas que el API y el front deben aplicar EXACTAMENTE
 * igual: si divergen, lo que se ve en pantalla no es lo que se guarda.
 *
 * PRECISION EN DECIMALES
 *
 * Los valores intermedios (toneladas, precios por tonelada, leyes, valores
 * por tonelada) conservan TODOS sus decimales antes de multiplicar; solo el
 * resultado final de cada importe monetario se redondea a 2 decimales (o a
 * enteros en soles para la detraccion).
 */
class CalculosDespacho
{
    /** Porcentaje de IGV por defecto (Peru). */
    public const IGV_POR_DEFECTO = 18.0;

    /** Porcentaje de detraccion por defecto del comprobante de flete. */
    public const DETRACCION_FLETE_POR_DEFECTO = 4.0;

    /** Porcentaje de detraccion por defecto del resto de comprobantes. */
    public const DETRACCION_ESTANDAR_POR_DEFECTO = 12.0;

    /** Porcentaje de merma por defecto en liquidaciones. */
    public const MERMA_POR_DEFECTO = 0.50;

    /** Kilogramos por saco de mineral. */
    public const KILOGRAMOS_POR_SACO = 50.0;

    /** Gramos por onza troy (conversion de ley g/TM a oz/TM). */
    public const GRAMOS_POR_ONZA = 31.1035;

    /** RUC del molino IOLITE (comprobantes autodetraibles). */
    public const RUC_MOLINO_IOLITE = '20606320648';

    /**
     * Redondeo monetario a 2 decimales.
     */
    public static function round2(float $valor): float
    {
        return round($valor, 2);
    }

    /**
     * Redondeo de pesos (toneladas) a 3 decimales.
     */
    public static function round3(float $valor): float
    {
        return round($valor, 3);
    }

    /**
     * Redondeo de la detraccion en soles a ENTEROS.
     */
    public static function round_detraccion(float $valor): float
    {
        return (float) round($valor);
    }

    /**
     * Convierte un monto en soles a CENTIMOS enteros.
     */
    public static function a_centavos(float $valor): int
    {
        return (int) round($valor * 100);
    }

    /**
     * IGV calculado preservando todos los decimales del subtotal y del porcentaje.
     */
    public static function calcular_igv(float $subtotal, float $porcentajeIgv): float
    {
        if ($porcentajeIgv <= 0 || $subtotal <= 0) {
            return 0.0;
        }

        return self::round2(($subtotal * $porcentajeIgv) / 100.0);
    }

    /**
     * Monto de la detraccion.
     *
     * En soles se redondea a ENTEROS (regla SUNAT). En dolares conserva 2
     * decimales y su equivalente en soles se redondea a enteros aparte.
     */
    public static function monto_detraccion(
        float $total,
        float $porcentaje,
        bool $redondearEntero = true
    ): float {
        if ($porcentaje <= 0 || $total <= 0) {
            return 0.0;
        }

        $exacto = ($total * $porcentaje) / 100.0;

        return $redondearEntero ? self::round_detraccion($exacto) : self::round2($exacto);
    }

    /**
     * Neto a pagar: el total menos la detraccion.
     *
     * El indicador de autodetraccion no altera este importe: solo indica que
     * al momento de pagar se paga el total en un solo movimiento.
     */
    public static function neto_a_pagar(
        float $total,
        float $montoDetraccion,
        bool $esAutodetraible = false
    ): float {
        return self::round2($total - $montoDetraccion);
    }

    /**
     * Monto de la detraccion en SOLES (siempre redondeado a ENTEROS).
     */
    public static function monto_detraccion_soles(float $montoDetraccion, float $tipoCambio): float
    {
        if ($montoDetraccion <= 0) {
            return 0.0;
        }

        return (float) round($montoDetraccion * $tipoCambio);
    }

    /**
     * Cascada de importes partiendo del SUBTOTAL (flete y liquidacion).
     *
     * subtotal -> igv -> total -> detraccion -> neto a pagar.
     *
     * @return array{
     *   subtotal: float,
     *   igv: float,
     *   total: float,
     *   monto_detraccion: float,
     *   neto_a_pagar: float
     * }
     */
    public static function calcular_importes(
        float $subtotal,
        float $porcentajeIgv,
        float $porcentajeDetraccion,
        bool $esAutodetraible = false,
        bool $detraccionEntera = true
    ): array {
        $subtotalExacto = max(0.0, $subtotal);
        $igvExacto = $porcentajeIgv > 0 ? ($subtotalExacto * $porcentajeIgv) / 100.0 : 0.0;
        $totalExacto = $subtotalExacto + $igvExacto;
        $detraccionExacta = $porcentajeDetraccion > 0 ? ($totalExacto * $porcentajeDetraccion) / 100.0 : 0.0;

        $subtotalFinal = self::round2($subtotalExacto);
        $igvFinal = self::round2($igvExacto);
        $totalFinal = self::round2($totalExacto);
        $montoDetraccion = $detraccionEntera
            ? self::round_detraccion($detraccionExacta)
            : self::round2($detraccionExacta);
        $netoAPagar = self::neto_a_pagar($totalFinal, $montoDetraccion, $esAutodetraible);

        return [
            'subtotal' => $subtotalFinal,
            'igv' => $igvFinal,
            'total' => $totalFinal,
            'monto_detraccion' => $montoDetraccion,
            'neto_a_pagar' => $netoAPagar,
        ];
    }

    /**
     * Cascada de importes partiendo del TOTAL con IGV incluido (molienda y analisis).
     *
     * Conserva todos los decimales intermedios y redondea solo al final.
     *
     * @return array{
     *   subtotal: float,
     *   igv: float,
     *   total: float,
     *   monto_detraccion: float,
     *   neto_a_pagar: float
     * }
     */
    public static function calcular_importes_desde_total(
        float $total,
        float $porcentajeIgv,
        float $porcentajeDetraccion,
        bool $esAutodetraible = false,
        bool $detraccionEntera = true
    ): array {
        $totalExacto = max(0.0, $total);
        $factor = 1.0 + ($porcentajeIgv > 0 ? $porcentajeIgv / 100.0 : 0.0);
        $subtotalExacto = $factor > 0 ? ($totalExacto / $factor) : $totalExacto;
        $igvExacto = $totalExacto - $subtotalExacto;
        $detraccionExacta = $porcentajeDetraccion > 0 ? ($totalExacto * $porcentajeDetraccion) / 100.0 : 0.0;

        $subtotalFinal = self::round2($subtotalExacto);
        $igvFinal = self::round2($igvExacto);
        $totalFinal = self::round2($totalExacto);
        $montoDetraccion = $detraccionEntera
            ? self::round_detraccion($detraccionExacta)
            : self::round2($detraccionExacta);
        $netoAPagar = self::neto_a_pagar($totalFinal, $montoDetraccion, $esAutodetraible);

        return [
            'subtotal' => $subtotalFinal,
            'igv' => $igvFinal,
            'total' => $totalFinal,
            'monto_detraccion' => $montoDetraccion,
            'neto_a_pagar' => $netoAPagar,
        ];
    }

    /**
     * Producto exacto de toneladas por precio por tonelada sin redondear
     * prematuramente, para que la cascada de impuestos use todos los decimales.
     */
    public static function subtotal_flete(float $toneladas, float $precioPorTonelada): float
    {
        return $toneladas * $precioPorTonelada;
    }

    /**
     * Deduce el valor pagable (US$/TM) de un elemento a partir de su ley,
     * unidad de ley, precio internacional y unidad de precio.
     */
    public static function calcular_pagable_elemento(
        float $ley,
        string $unidadMedida,
        float $precio,
        string $unidadMedidaPrecio
    ): float {
        if ($ley <= 0 || $precio <= 0) {
            return 0.0;
        }

        if ($unidadMedidaPrecio === 'Onzas') {
            $onzasPorTm = match ($unidadMedida) {
                'Gramos' => $ley / self::GRAMOS_POR_ONZA,
                'Onzas' => $ley,
                'Porcentaje' => (($ley / 100.0) * 1000000.0) / self::GRAMOS_POR_ONZA,
                default => 0.0,
            };

            return self::round2($onzasPorTm * $precio);
        }

        // Unidad de precio: Toneladas
        $toneladasPorTm = match ($unidadMedida) {
            'Porcentaje' => $ley / 100.0,
            'Gramos' => $ley / 1000000.0,
            'Onzas' => ($ley * self::GRAMOS_POR_ONZA) / 1000000.0,
            default => 0.0,
        };

        return self::round2($toneladasPorTm * $precio);
    }

    /**
     * Peso de la guia remitente en TONELADAS, a partir de los sacos.
     */
    public static function peso_guia_toneladas(int $cantidadSacos): float
    {
        return self::round2(($cantidadSacos * self::KILOGRAMOS_POR_SACO) / 1000);
    }

    /**
     * Codigo del cliente de un analisis PROPIO.
     */
    public static function codigo_cliente_analisis_propio(string $nombreLabor, int $cantidadSacos): string
    {
        $labor = strtoupper(trim($nombreLabor));

        return $labor . '-' . $cantidadSacos;
    }
}
