<?php

namespace App\Modules\CompraCarbon\Data;

use App\Models\AnticipoProveedor;
use App\Models\CargaCompraCarbon;
use App\Models\ComprobanteCompraCarbon;
use App\Models\ComprobanteTransporteCarbon;
use App\Models\PagoCompraCarbon;
use App\Models\PagoTransporteCarbon;
use App\Models\TransaccionAnticipoProveedor;
use App\Shared\Enums\CompraCarbon\EstadoCargaCompraCarbon;
use App\Shared\Enums\CompraCarbon\EstadoCompraCarbon;
use App\Shared\Enums\CompraCarbon\EstadoComprobanteCarbon;
use Illuminate\Support\Facades\DB;

class CompraCarbonPagosData
{
    /**
     * Registra un comprobante del proveedor (cuando la compra aplica IGV).
     *
     * Cascada contable: subtotal -> base imponible -> IGV -> importe total ->
     * detraccion -> monto neto. Los porcentajes (IGV y detraccion) los
     * gobierna la compra, no el comprobante.
     *
     * @param array{
     *   id_compra_carbon: int,
     *   id_empleado_registro: int,
     *   codigo_comprobante: string,
     *   fecha_emision: string,
     *   observacion?: string|null,
     *   evidencias?: mixed,
     *   ids_cargas: array<int>,
     *   anticipos?: array<int, array{id_anticipo_proveedor: int, monto_retirado: float}>
     * } $d
     */
    public static function registrar_comprobante_proveedor(array $d): int
    {
        return DB::transaction(function () use ($d) {
            $idCompra = (int) $d['id_compra_carbon'];
            $idsCargas = $d['ids_cargas'];

            $compra = DB::table('compra_carbon')->where('id', $idCompra)->first();
            if ($compra === null) {
                throw new \RuntimeException('Compra no encontrada');
            }
            $porcentajeIgv = (float) $compra->porcentaje_igv;
            $porcentajeDetraccion = (float) $compra->porcentaje_detraccion;

            // Subtotal: suma del subtotal de las cargas seleccionadas.
            $totalCargas = (float) DB::table('carga_compra_carbon')
                ->where('id_compra_carbon', $idCompra)
                ->whereIn('id', $idsCargas)
                ->sum('subtotal');

            // Procesar anticipos si se proporcionaron
            $anticipos = $d['anticipos'] ?? [];
            $totalAnticipos = 0.0;
            $transaccionesAnticipos = [];

            foreach ($anticipos as $ant) {
                $idAnt = (int) $ant['id_anticipo_proveedor'];
                $montoRetirado = round((float) $ant['monto_retirado'], 2);
                if ($montoRetirado <= 0) {
                    continue;
                }

                $antDb = DB::table('anticipo_proveedor')->where('id', $idAnt)->lockForUpdate()->first();
                if ($antDb === null) {
                    throw new \RuntimeException("Anticipo {$idAnt} no encontrado");
                }
                $saldoActual = (float) $antDb->saldo_actual;
                if ($saldoActual < $montoRetirado - 0.01) {
                    throw new \RuntimeException("Saldo insuficiente en el anticipo {$idAnt}. Saldo disponible: {$saldoActual}");
                }

                $nuevoSaldo = max(0.0, round($saldoActual - $montoRetirado, 2));
                $nuevoEstado = $nuevoSaldo <= 0.001 ? 'Sin Saldo' : 'Con Saldo';

                DB::table('anticipo_proveedor')
                    ->where('id', $idAnt)
                    ->update([
                        'saldo_actual' => $nuevoSaldo,
                        'estado' => $nuevoEstado,
                    ]);

                $totalAnticipos += $montoRetirado;
                $transaccionesAnticipos[] = [
                    'id_anticipo_proveedor' => $idAnt,
                    'monto_retirado' => $montoRetirado,
                ];
            }

            // Los anticipos amortizados reducen la base imponible.
            $baseImponible = max(0.0, round($totalCargas - $totalAnticipos, 2));
            $montoIgv = $porcentajeIgv > 0 ? round($baseImponible * ($porcentajeIgv / 100), 2) : 0.0;
            $importeTotal = round($baseImponible + $montoIgv, 2);
            // La detracción se redondea a entero (sin decimales), igual que
            // en el registro de cargas.
            $montoDetraccion = $porcentajeDetraccion > 0
                ? round($importeTotal * ($porcentajeDetraccion / 100))
                : 0.0;
            $montoNeto = round($importeTotal - $montoDetraccion, 2);

            $evidenciasJson = isset($d['evidencias']) && $d['evidencias'] !== null
                ? (is_string($d['evidencias']) ? $d['evidencias'] : json_encode($d['evidencias'], JSON_UNESCAPED_UNICODE))
                : null;

            $idComprobante = ComprobanteCompraCarbon::insertGetId([
                'id_empleado_registro' => (int) $d['id_empleado_registro'],
                'id_compra_carbon' => $idCompra,
                'codigo_comprobante' => (string) $d['codigo_comprobante'],
                'fecha_emision' => (string) $d['fecha_emision'],
                'observacion' => $d['observacion'] ?? null,
                'evidencias' => $evidenciasJson,
                'subtotal' => round($totalCargas, 2),
                'monto_pagado_anticipos' => $totalAnticipos,
                'base_imponible' => $baseImponible,
                'monto_igv' => $montoIgv,
                'importe_total' => $importeTotal,
                'monto_detraccion' => $montoDetraccion,
                'monto_neto' => $montoNeto,
                'avance_pago_detraccion' => 0.0,
                'avance_pago_neto' => 0.0,
                'created_at' => now()->toDateTimeString(),
                'estado' => EstadoComprobanteCarbon::PendienteDePago->value,
            ]);

            // Asignar transacciones de anticipo con id_comprobante_compra_carbon
            foreach ($transaccionesAnticipos as $t) {
                TransaccionAnticipoProveedor::insert([
                    'id_anticipo_proveedor' => $t['id_anticipo_proveedor'],
                    'id_compra_carbon' => $idCompra,
                    'id_comprobante_compra_carbon' => $idComprobante,
                    'id_pago_compra_carbon' => null,
                    'monto_retirado' => $t['monto_retirado'],
                ]);
            }

            // Asignar el id_comprobante a las cargas seleccionadas
            DB::table('carga_compra_carbon')
                ->where('id_compra_carbon', $idCompra)
                ->whereIn('id', $idsCargas)
                ->update(['id_comprobante_compra_carbon' => $idComprobante]);

            return $idComprobante;
        });
    }

    /**
     * Registra un pago de proveedor contra comprobante o directo.
     * @param array<string, mixed> $d
     */
    public static function registrar_pago_proveedor(array $d): int
    {
        return DB::transaction(function () use ($d) {
            $idCompra = (int) $d['id_compra_carbon'];
            $idComprobante = isset($d['id_comprobante_compra_carbon']) && (int) $d['id_comprobante_compra_carbon'] > 0
                ? (int) $d['id_comprobante_compra_carbon']
                : null;
            $esDetraccion = !empty($d['es_para_detraccion']);
            $montoPagado = round((float) $d['monto_pagado'], 2);

            $evidenciasJson = isset($d['evidencias']) && $d['evidencias'] !== null
                ? (is_string($d['evidencias']) ? $d['evidencias'] : json_encode($d['evidencias'], JSON_UNESCAPED_UNICODE))
                : null;

            // Comprobante (compra con IGV): el pago no puede exceder el saldo
            // pendiente, ni en la parte neta ni en la de detraccion.
            $cmp = null;
            if ($idComprobante !== null) {
                $cmp = DB::table('comprobante_compra_carbon')->where('id', $idComprobante)->lockForUpdate()->first();
                if ($cmp === null) {
                    throw new \RuntimeException('Comprobante no encontrado');
                }
                $pendiente = $esDetraccion
                    ? (float) $cmp->monto_detraccion - (float) $cmp->avance_pago_detraccion
                    : (float) $cmp->monto_neto - (float) $cmp->avance_pago_neto;
                $pendiente = max(0.0, round($pendiente, 2));
                if (round($montoPagado - $pendiente, 2) > 0.01) {
                    throw new \RuntimeException(
                        'El monto a pagar supera el saldo pendiente del comprobante (S/ ' . number_format($pendiente, 2) . ')'
                    );
                }
            } else {
                // Pago directo (compra sin IGV): el efectivo pagado mas los
                // anticipos amortizados no puede superar el importe de las
                // cargas seleccionadas.
                $idsCargas = $d['ids_cargas'] ?? [];
                $totalAnticipos = 0.0;
                foreach (($d['anticipos'] ?? []) as $ant) {
                    $totalAnticipos += round((float) ($ant['monto_retirado'] ?? 0), 2);
                }
                if (!empty($idsCargas)) {
                    $totalCobrar = (float) DB::table('carga_compra_carbon')
                        ->where('id_compra_carbon', $idCompra)
                        ->whereIn('id', $idsCargas)
                        ->sum('neto_a_pagar');
                    $totalCobrar = round($totalCobrar, 2);
                    if ($totalCobrar > 0 && round($montoPagado + $totalAnticipos - $totalCobrar, 2) > 0.01) {
                        throw new \RuntimeException(
                            'El monto a pagar mas los anticipos aplicados supera el importe de las cargas seleccionadas (S/ ' . number_format($totalCobrar, 2) . ')'
                        );
                    }
                }
            }

            $idPago = PagoCompraCarbon::insertGetId([
                'id_compra_carbon' => $idCompra,
                'id_comprobante_compra_carbon' => $idComprobante,
                'id_cuenta_bancaria_empresa' => isset($d['id_cuenta_bancaria_empresa']) && (int) $d['id_cuenta_bancaria_empresa'] > 0
                    ? (int) $d['id_cuenta_bancaria_empresa']
                    : null,
                'id_cuenta_bancaria_proveedor' => isset($d['id_cuenta_bancaria_proveedor']) && (int) $d['id_cuenta_bancaria_proveedor'] > 0
                    ? (int) $d['id_cuenta_bancaria_proveedor']
                    : null,
                'id_empleado_registro' => (int) $d['id_empleado_registro'],
                'medio_pago' => (string) $d['medio_pago'],
                'numero_operacion' => $d['numero_operacion'] ?? null,
                'fecha_hora_pago' => (string) $d['fecha_hora_pago'],
                'es_para_detraccion' => $esDetraccion ? 1 : 0,
                'observacion' => $d['observacion'] ?? null,
                'evidencias' => $evidenciasJson,
                'monto_pagado' => $montoPagado,
                'created_at' => now()->toDateTimeString(),
            ]);

            // Si es con comprobante: actualizar avances del comprobante
            if ($idComprobante !== null) {
                $nuevoAvanceDetraccion = (float) $cmp->avance_pago_detraccion;
                $nuevoAvanceNeto = (float) $cmp->avance_pago_neto;

                if ($esDetraccion) {
                    $nuevoAvanceDetraccion = round($nuevoAvanceDetraccion + $montoPagado, 2);
                } else {
                    $nuevoAvanceNeto = round($nuevoAvanceNeto + $montoPagado, 2);
                }

                $estadoCmp = EstadoComprobanteCarbon::resolver(
                    totalNeto: (float) $cmp->monto_neto,
                    montoDetraccion: (float) $cmp->monto_detraccion,
                    netoPagado: $nuevoAvanceNeto,
                    detraccionPagada: $nuevoAvanceDetraccion
                );

                DB::table('comprobante_compra_carbon')
                    ->where('id', $idComprobante)
                    ->update([
                        'avance_pago_detraccion' => $nuevoAvanceDetraccion,
                        'avance_pago_neto' => $nuevoAvanceNeto,
                        'estado' => $estadoCmp->value,
                    ]);

                // Si el comprobante quedó Pagado, marcar las cargas asociadas como Pagado
                if ($estadoCmp === EstadoComprobanteCarbon::Pagado) {
                    DB::table('carga_compra_carbon')
                        ->where('id_comprobante_compra_carbon', $idComprobante)
                        ->update(['estado' => EstadoCargaCompraCarbon::Pagado->value]);
                }
            } else {
                // Pago directo sin comprobante (compra sin IGV):
                // Asignar cargas seleccionadas y procesar anticipos si los hay
                $idsCargas = $d['ids_cargas'] ?? [];
                if (!empty($idsCargas)) {
                    DB::table('carga_compra_carbon')
                        ->where('id_compra_carbon', $idCompra)
                        ->whereIn('id', $idsCargas)
                        ->update([
                            'id_pago_compra_carbon' => $idPago,
                            'estado' => EstadoCargaCompraCarbon::Pagado->value,
                        ]);
                }

                $anticipos = $d['anticipos'] ?? [];
                foreach ($anticipos as $ant) {
                    $idAnt = (int) $ant['id_anticipo_proveedor'];
                    $montoRet = round((float) $ant['monto_retirado'], 2);
                    if ($montoRet <= 0)
                        continue;

                    $antDb = DB::table('anticipo_proveedor')->where('id', $idAnt)->lockForUpdate()->first();
                    if ($antDb === null) {
                        throw new \RuntimeException("Anticipo {$idAnt} no encontrado");
                    }
                    $saldoAct = (float) $antDb->saldo_actual;
                    if ($saldoAct < $montoRet - 0.01) {
                        throw new \RuntimeException("Saldo insuficiente en el anticipo {$idAnt}. Saldo disponible: {$saldoAct}");
                    }
                    $nuevoSal = max(0.0, round($saldoAct - $montoRet, 2));
                    DB::table('anticipo_proveedor')->where('id', $idAnt)->update([
                        'saldo_actual' => $nuevoSal,
                        'estado' => $nuevoSal <= 0.001 ? 'Sin Saldo' : 'Con Saldo',
                    ]);

                    TransaccionAnticipoProveedor::insert([
                        'id_anticipo_proveedor' => $idAnt,
                        'id_compra_carbon' => $idCompra,
                        'id_comprobante_compra_carbon' => null,
                        'id_pago_compra_carbon' => $idPago,
                        'monto_retirado' => $montoRet,
                    ]);
                }
            }

            self::revisar_cierre_automatico_compra($idCompra);

            return $idPago;
        });
    }

    /**
     * Registra un comprobante de transporte/flete.
     *
     * Cascada contable del flete: subtotal -> IGV del flete -> importe total
     * -> detraccion del flete -> monto neto. Los porcentajes los gobierna la
     * compra de carbon.
     *
     * @param array<string, mixed> $d
     */
    public static function registrar_comprobante_transporte(array $d): int
    {
        return DB::transaction(function () use ($d) {
            $idCompra = (int) $d['id_compra_carbon'];
            $idTransportista = (int) $d['id_transportista'];
            $idsCargas = $d['ids_cargas'];

            $compra = DB::table('compra_carbon')->where('id', $idCompra)->first();
            if ($compra === null) {
                throw new \RuntimeException('Compra no encontrada');
            }
            $porcentajeIgvFlete = (float) $compra->porcentaje_igv_flete;
            $porcentajeDetraccionFlete = (float) $compra->porcentaje_detraccion_flete;

            // Subtotal: suma del flete subtotal de las cargas seleccionadas.
            $subtotal = (float) DB::table('carga_compra_carbon')
                ->where('id_compra_carbon', $idCompra)
                ->whereIn('id', $idsCargas)
                ->sum('flete_subtotal');

            $montoIgv = $porcentajeIgvFlete > 0 ? round($subtotal * ($porcentajeIgvFlete / 100), 2) : 0.0;
            $importeTotal = round($subtotal + $montoIgv, 2);
            $montoDetraccion = $porcentajeDetraccionFlete > 0
                ? round($importeTotal * ($porcentajeDetraccionFlete / 100))
                : 0.0;
            $montoNeto = round($importeTotal - $montoDetraccion, 2);

            $evidenciasJson = isset($d['evidencias']) && $d['evidencias'] !== null
                ? (is_string($d['evidencias']) ? $d['evidencias'] : json_encode($d['evidencias'], JSON_UNESCAPED_UNICODE))
                : null;

            $idComprobante = ComprobanteTransporteCarbon::insertGetId([
                'id_compra_carbon' => $idCompra,
                'id_empleado_registro' => (int) $d['id_empleado_registro'],
                'id_transportista' => $idTransportista,
                'codigo_comprobante' => (string) $d['codigo_comprobante'],
                'fecha_emision' => (string) $d['fecha_emision'],
                'observacion' => $d['observacion'] ?? null,
                'evidencias' => $evidenciasJson,
                'subtotal' => round($subtotal, 2),
                'monto_igv' => $montoIgv,
                'importe_total' => $importeTotal,
                'monto_detraccion' => $montoDetraccion,
                'monto_neto' => $montoNeto,
                'avance_pago_detraccion' => 0.0,
                'avance_pago_neto' => 0.0,
                'created_at' => now()->toDateTimeString(),
                'estado' => EstadoComprobanteCarbon::PendienteDePago->value,
            ]);

            DB::table('carga_compra_carbon')
                ->where('id_compra_carbon', $idCompra)
                ->whereIn('id', $idsCargas)
                ->update(['id_comprobante_transporte_carbon' => $idComprobante]);

            return $idComprobante;
        });
    }

    /**
     * Registra un pago de transporte/flete.
     * @param array<string, mixed> $d
     */
    public static function registrar_pago_transporte(array $d): int
    {
        return DB::transaction(function () use ($d) {
            $idCompra = (int) $d['id_compra_carbon'];
            $idComprobanteTransporte = (int) $d['id_comprobante_transporte_carbon'];
            $esDetraccion = !empty($d['es_para_detraccion']);
            $montoPagado = round((float) $d['monto_pagado'], 2);

            $evidenciasJson = isset($d['evidencias']) && $d['evidencias'] !== null
                ? (is_string($d['evidencias']) ? $d['evidencias'] : json_encode($d['evidencias'], JSON_UNESCAPED_UNICODE))
                : null;

            $idPago = PagoTransporteCarbon::insertGetId([
                'id_compra_carbon' => $idCompra,
                'id_comprobante_transporte_carbon' => $idComprobanteTransporte,
                'id_cuenta_bancaria_empresa' => isset($d['id_cuenta_bancaria_empresa']) && (int) $d['id_cuenta_bancaria_empresa'] > 0
                    ? (int) $d['id_cuenta_bancaria_empresa']
                    : null,
                'id_cuenta_bancaria_transportista' => isset($d['id_cuenta_bancaria_transportista']) && (int) $d['id_cuenta_bancaria_transportista'] > 0
                    ? (int) $d['id_cuenta_bancaria_transportista']
                    : null,
                'id_empleado_registro' => (int) $d['id_empleado_registro'],
                'medio_pago' => (string) $d['medio_pago'],
                'numero_operacion' => $d['numero_operacion'] ?? null,
                'fecha_hora_pago' => (string) $d['fecha_hora_pago'],
                'es_para_detraccion' => $esDetraccion ? 1 : 0,
                'observacion' => $d['observacion'] ?? null,
                'evidencias' => $evidenciasJson,
                'monto_pagado' => $montoPagado,
                'created_at' => now()->toDateTimeString(),
            ]);

            $cmp = DB::table('comprobante_transporte_carbon')->where('id', $idComprobanteTransporte)->lockForUpdate()->first();
            if ($cmp === null) {
                throw new \RuntimeException('Comprobante de transporte no encontrado');
            }

            // El pago no puede exceder el saldo pendiente del comprobante.
            $pendiente = $esDetraccion
                ? (float) $cmp->monto_detraccion - (float) $cmp->avance_pago_detraccion
                : (float) $cmp->monto_neto - (float) $cmp->avance_pago_neto;
            $pendiente = max(0.0, round($pendiente, 2));
            if (round($montoPagado - $pendiente, 2) > 0.01) {
                throw new \RuntimeException(
                    'El monto a pagar supera el saldo pendiente del comprobante de transporte (S/ ' . number_format($pendiente, 2) . ')'
                );
            }

            $nuevoAvanceDetraccion = (float) $cmp->avance_pago_detraccion;
            $nuevoAvanceNeto = (float) $cmp->avance_pago_neto;

            if ($esDetraccion) {
                $nuevoAvanceDetraccion = round($nuevoAvanceDetraccion + $montoPagado, 2);
            } else {
                $nuevoAvanceNeto = round($nuevoAvanceNeto + $montoPagado, 2);
            }

            $estadoCmp = EstadoComprobanteCarbon::resolver(
                totalNeto: (float) $cmp->monto_neto,
                montoDetraccion: (float) $cmp->monto_detraccion,
                netoPagado: $nuevoAvanceNeto,
                detraccionPagada: $nuevoAvanceDetraccion
            );

            DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobanteTransporte)
                ->update([
                    'avance_pago_detraccion' => $nuevoAvanceDetraccion,
                    'avance_pago_neto' => $nuevoAvanceNeto,
                    'estado' => $estadoCmp->value,
                ]);

            return $idPago;
        });
    }

    /**
     * Si todas las cargas de la compra están Pagadas, pasa el estado de la compra a Pagado.
     */
    private static function revisar_cierre_automatico_compra(int $idCompra): void
    {
        CompraCarbonData::recalcular_estado_compra($idCompra);
    }

    /**
     * Devuelve el monto retirado de cada transaccion a su anticipo_proveedor
     * y elimina las transacciones.
     *
     * @param array<int, object> $transacciones
     */
    private static function restituir_anticipos_proveedor(array $transacciones): void
    {
        foreach ($transacciones as $t) {
            $idAnt = (int) $t->id_anticipo_proveedor;
            $monto = round((float) $t->monto_retirado, 2);

            if ($monto > 0) {
                $antDb = DB::table('anticipo_proveedor')->where('id', $idAnt)->lockForUpdate()->first();
                if ($antDb !== null) {
                    $saldoInicial = (float) $antDb->saldo_inicial;
                    $nuevoSaldo = round((float) $antDb->saldo_actual + $monto, 2);
                    if ($saldoInicial > 0 && $nuevoSaldo > $saldoInicial) {
                        $nuevoSaldo = $saldoInicial;
                    }
                    $updateAnt = ['saldo_actual' => $nuevoSaldo];
                    if ($antDb->estado !== 'Anulado') {
                        $updateAnt['estado'] = $nuevoSaldo <= 0.001 ? 'Sin Saldo' : 'Con Saldo';
                    }
                    DB::table('anticipo_proveedor')->where('id', $idAnt)->update($updateAnt);
                }
            }

            DB::table('transaccion_anticipo_proveedor')->where('id', (int) $t->id)->delete();
        }
    }

    /**
     * Valida que la compra exista y no este Cerrada ni Anulada.
     */
    private static function validar_compra_modificable(int $idCompra): object
    {
        $compra = DB::table('compra_carbon')->where('id', $idCompra)->first();
        if ($compra === null) {
            throw new \RuntimeException('Compra de carbón no encontrada');
        }
        if (in_array($compra->estado, [EstadoCompraCarbon::Cerrado->value, EstadoCompraCarbon::Anulado->value], true)) {
            throw new \RuntimeException("No se puede modificar una compra en estado '{$compra->estado}'");
        }
        return $compra;
    }

    /**
     * Actualiza datos editables de un comprobante de proveedor.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_comprobante_proveedor(int $idCompra, int $idComprobante, array $d): void
    {
        DB::transaction(function () use ($idCompra, $idComprobante, $d) {
            self::validar_compra_modificable($idCompra);

            $cmp = DB::table('comprobante_compra_carbon')
                ->where('id', $idComprobante)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($cmp === null) {
                throw new \RuntimeException('Comprobante del proveedor no encontrado');
            }

            $update = [];
            if (array_key_exists('codigo_comprobante', $d)) {
                $update['codigo_comprobante'] = (string) $d['codigo_comprobante'];
            }
            if (array_key_exists('fecha_emision', $d)) {
                $update['fecha_emision'] = (string) $d['fecha_emision'];
            }
            if (array_key_exists('observacion', $d)) {
                $update['observacion'] = $d['observacion'] !== '' ? $d['observacion'] : null;
            }

            if (!empty($update)) {
                DB::table('comprobante_compra_carbon')
                    ->where('id', $idComprobante)
                    ->update($update);
            }
        });
    }

    /**
     * Elimina un comprobante de proveedor si no tiene pagos asociados.
     * Restituye los anticipos usados y desvincula las cargas.
     */
    public static function eliminar_comprobante_proveedor(int $idCompra, int $idComprobante): void
    {
        DB::transaction(function () use ($idCompra, $idComprobante) {
            self::validar_compra_modificable($idCompra);

            $cmp = DB::table('comprobante_compra_carbon')
                ->where('id', $idComprobante)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($cmp === null) {
                throw new \RuntimeException('Comprobante del proveedor no encontrado');
            }

            $cantPagos = (int) DB::table('pago_compra_carbon')
                ->where('id_comprobante_compra_carbon', $idComprobante)
                ->count();

            if ($cantPagos > 0) {
                throw new \RuntimeException(
                    "No se puede eliminar el comprobante porque tiene {$cantPagos} pago(s) registrado(s). Elimina primero los pagos."
                );
            }

            $transacciones = DB::table('transaccion_anticipo_proveedor')
                ->where('id_comprobante_compra_carbon', $idComprobante)
                ->get()
                ->all();

            self::restituir_anticipos_proveedor($transacciones);

            DB::table('carga_compra_carbon')
                ->where('id_comprobante_compra_carbon', $idComprobante)
                ->update([
                    'id_comprobante_compra_carbon' => null,
                    'estado' => EstadoCargaCompraCarbon::EnLiquidacion->value,
                ]);

            DB::table('comprobante_compra_carbon')
                ->where('id', $idComprobante)
                ->delete();

            CompraCarbonData::recalcular_estado_compra($idCompra);
        });
    }

    /**
     * Actualiza datos editables de un comprobante de transporte.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_comprobante_transporte(int $idCompra, int $idComprobante, array $d): void
    {
        DB::transaction(function () use ($idCompra, $idComprobante, $d) {
            self::validar_compra_modificable($idCompra);

            $cmp = DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobante)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($cmp === null) {
                throw new \RuntimeException('Comprobante de transporte no encontrado');
            }

            $update = [];
            if (array_key_exists('codigo_comprobante', $d)) {
                $update['codigo_comprobante'] = (string) $d['codigo_comprobante'];
            }
            if (array_key_exists('fecha_emision', $d)) {
                $update['fecha_emision'] = (string) $d['fecha_emision'];
            }
            if (array_key_exists('observacion', $d)) {
                $update['observacion'] = $d['observacion'] !== '' ? $d['observacion'] : null;
            }

            if (!empty($update)) {
                DB::table('comprobante_transporte_carbon')
                    ->where('id', $idComprobante)
                    ->update($update);
            }
        });
    }

    /**
     * Elimina un comprobante de transporte si no tiene pagos asociados.
     * Desvincula las cargas asociadas al comprobante.
     */
    public static function eliminar_comprobante_transporte(int $idCompra, int $idComprobante): void
    {
        DB::transaction(function () use ($idCompra, $idComprobante) {
            self::validar_compra_modificable($idCompra);

            $cmp = DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobante)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($cmp === null) {
                throw new \RuntimeException('Comprobante de transporte no encontrado');
            }

            $cantPagos = (int) DB::table('pago_transporte_carbon')
                ->where('id_comprobante_transporte_carbon', $idComprobante)
                ->count();

            if ($cantPagos > 0) {
                throw new \RuntimeException(
                    "No se puede eliminar el comprobante de transporte porque tiene {$cantPagos} pago(s) registrado(s). Elimina primero los pagos."
                );
            }

            DB::table('carga_compra_carbon')
                ->where('id_comprobante_transporte_carbon', $idComprobante)
                ->update(['id_comprobante_transporte_carbon' => null]);

            DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobante)
                ->delete();
        });
    }

    /**
     * Edita un pago al proveedor y recalcula los avances y estados del comprobante y la compra.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_pago_proveedor(int $idCompra, int $idPago, array $d): void
    {
        DB::transaction(function () use ($idCompra, $idPago, $d) {
            self::validar_compra_modificable($idCompra);

            $pago = DB::table('pago_compra_carbon')
                ->where('id', $idPago)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($pago === null) {
                throw new \RuntimeException('Pago al proveedor no encontrado');
            }

            $idComprobante = $pago->id_comprobante_compra_carbon ? (int) $pago->id_comprobante_compra_carbon : null;
            $esDetraccion = array_key_exists('es_para_detraccion', $d)
                ? !empty($d['es_para_detraccion'])
                : !empty($pago->es_para_detraccion);
            $montoPagado = array_key_exists('monto_pagado', $d)
                ? round((float) $d['monto_pagado'], 2)
                : round((float) $pago->monto_pagado, 2);

            $medioPago = array_key_exists('medio_pago', $d)
                ? (string) $d['medio_pago']
                : (string) $pago->medio_pago;

            if ($idComprobante !== null) {
                $cmp = DB::table('comprobante_compra_carbon')
                    ->where('id', $idComprobante)
                    ->lockForUpdate()
                    ->first();
                if ($cmp === null) {
                    throw new \RuntimeException('Comprobante asociado no encontrado');
                }

                $otrosPagos = DB::table('pago_compra_carbon')
                    ->where('id_comprobante_compra_carbon', $idComprobante)
                    ->where('id', '<>', $idPago)
                    ->get();

                $otrosNeto = 0.0;
                $otrosDetr = 0.0;
                foreach ($otrosPagos as $op) {
                    if (!empty($op->es_para_detraccion)) {
                        $otrosDetr += (float) $op->monto_pagado;
                    } else {
                        $otrosNeto += (float) $op->monto_pagado;
                    }
                }
                $otrosNeto = round($otrosNeto, 2);
                $otrosDetr = round($otrosDetr, 2);

                $limite = $esDetraccion
                    ? max(0.0, round((float) $cmp->monto_detraccion - $otrosDetr, 2))
                    : max(0.0, round((float) $cmp->monto_neto - $otrosNeto, 2));

                if (round($montoPagado - $limite, 2) > 0.01) {
                    throw new \RuntimeException(
                        'El monto a pagar supera el saldo disponible del comprobante (S/ ' . number_format($limite, 2) . ')'
                    );
                }

                DB::table('pago_compra_carbon')
                    ->where('id', $idPago)
                    ->update([
                        'id_cuenta_bancaria_empresa' => $medioPago === 'Efectivo'
                            ? null
                            : (isset($d['id_cuenta_bancaria_empresa']) && (int) $d['id_cuenta_bancaria_empresa'] > 0
                                ? (int) $d['id_cuenta_bancaria_empresa']
                                : $pago->id_cuenta_bancaria_empresa),
                        'id_cuenta_bancaria_proveedor' => $medioPago === 'Efectivo'
                            ? null
                            : (isset($d['id_cuenta_bancaria_proveedor']) && (int) $d['id_cuenta_bancaria_proveedor'] > 0
                                ? (int) $d['id_cuenta_bancaria_proveedor']
                                : $pago->id_cuenta_bancaria_proveedor),
                        'medio_pago' => $medioPago,
                        'numero_operacion' => array_key_exists('numero_operacion', $d)
                            ? ($d['numero_operacion'] !== '' ? $d['numero_operacion'] : null)
                            : $pago->numero_operacion,
                        'fecha_hora_pago' => array_key_exists('fecha_hora_pago', $d)
                            ? (string) $d['fecha_hora_pago']
                            : (string) $pago->fecha_hora_pago,
                        'es_para_detraccion' => $esDetraccion ? 1 : 0,
                        'monto_pagado' => $montoPagado,
                        'observacion' => array_key_exists('observacion', $d)
                            ? ($d['observacion'] !== '' ? $d['observacion'] : null)
                            : $pago->observacion,
                    ]);

                $nuevoAvanceNeto = round($otrosNeto + ($esDetraccion ? 0.0 : $montoPagado), 2);
                $nuevoAvanceDetr = round($otrosDetr + ($esDetraccion ? $montoPagado : 0.0), 2);

                $estadoCmp = EstadoComprobanteCarbon::resolver(
                    totalNeto: (float) $cmp->monto_neto,
                    montoDetraccion: (float) $cmp->monto_detraccion,
                    netoPagado: $nuevoAvanceNeto,
                    detraccionPagada: $nuevoAvanceDetr
                );

                DB::table('comprobante_compra_carbon')
                    ->where('id', $idComprobante)
                    ->update([
                        'avance_pago_neto' => $nuevoAvanceNeto,
                        'avance_pago_detraccion' => $nuevoAvanceDetr,
                        'estado' => $estadoCmp->value,
                    ]);

                DB::table('carga_compra_carbon')
                    ->where('id_comprobante_compra_carbon', $idComprobante)
                    ->update([
                        'estado' => $estadoCmp === EstadoComprobanteCarbon::Pagado
                            ? EstadoCargaCompraCarbon::Pagado->value
                            : EstadoCargaCompraCarbon::EnLiquidacion->value,
                    ]);
            } else {
                $totalAnticipos = (float) DB::table('transaccion_anticipo_proveedor')
                    ->where('id_pago_compra_carbon', $idPago)
                    ->sum('monto_retirado');
                $totalCargas = (float) DB::table('carga_compra_carbon')
                    ->where('id_pago_compra_carbon', $idPago)
                    ->sum('neto_a_pagar');
                $totalCargas = round($totalCargas, 2);

                if ($totalCargas > 0 && round($montoPagado + $totalAnticipos - $totalCargas, 2) > 0.01) {
                    throw new \RuntimeException(
                        'El monto a pagar más los anticipos aplicados supera el importe de las cargas asociadas (S/ ' . number_format($totalCargas, 2) . ')'
                    );
                }

                DB::table('pago_compra_carbon')
                    ->where('id', $idPago)
                    ->update([
                        'id_cuenta_bancaria_empresa' => $medioPago === 'Efectivo'
                            ? null
                            : (isset($d['id_cuenta_bancaria_empresa']) && (int) $d['id_cuenta_bancaria_empresa'] > 0
                                ? (int) $d['id_cuenta_bancaria_empresa']
                                : $pago->id_cuenta_bancaria_empresa),
                        'id_cuenta_bancaria_proveedor' => $medioPago === 'Efectivo'
                            ? null
                            : (isset($d['id_cuenta_bancaria_proveedor']) && (int) $d['id_cuenta_bancaria_proveedor'] > 0
                                ? (int) $d['id_cuenta_bancaria_proveedor']
                                : $pago->id_cuenta_bancaria_proveedor),
                        'medio_pago' => $medioPago,
                        'numero_operacion' => array_key_exists('numero_operacion', $d)
                            ? ($d['numero_operacion'] !== '' ? $d['numero_operacion'] : null)
                            : $pago->numero_operacion,
                        'fecha_hora_pago' => array_key_exists('fecha_hora_pago', $d)
                            ? (string) $d['fecha_hora_pago']
                            : (string) $pago->fecha_hora_pago,
                        'monto_pagado' => $montoPagado,
                        'observacion' => array_key_exists('observacion', $d)
                            ? ($d['observacion'] !== '' ? $d['observacion'] : null)
                            : $pago->observacion,
                    ]);
            }

            CompraCarbonData::recalcular_estado_compra($idCompra);
        });
    }

    /**
     * Elimina un pago al proveedor.
     * - Si pertenece a un comprobante: recalcula avances y estado del comprobante y de sus cargas.
     * - Si es pago directo (sin IGV): restituye anticipos aplicados y libera las cargas asociadas.
     */
    public static function eliminar_pago_proveedor(int $idCompra, int $idPago): void
    {
        DB::transaction(function () use ($idCompra, $idPago) {
            self::validar_compra_modificable($idCompra);

            $pago = DB::table('pago_compra_carbon')
                ->where('id', $idPago)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($pago === null) {
                throw new \RuntimeException('Pago al proveedor no encontrado');
            }

            $idComprobante = $pago->id_comprobante_compra_carbon ? (int) $pago->id_comprobante_compra_carbon : null;

            if ($idComprobante !== null) {
                $cmp = DB::table('comprobante_compra_carbon')
                    ->where('id', $idComprobante)
                    ->lockForUpdate()
                    ->first();

                DB::table('pago_compra_carbon')->where('id', $idPago)->delete();

                if ($cmp !== null) {
                    $restantes = DB::table('pago_compra_carbon')
                        ->where('id_comprobante_compra_carbon', $idComprobante)
                        ->get();

                    $avanceNeto = 0.0;
                    $avanceDetr = 0.0;
                    foreach ($restantes as $r) {
                        if (!empty($r->es_para_detraccion)) {
                            $avanceDetr += (float) $r->monto_pagado;
                        } else {
                            $avanceNeto += (float) $r->monto_pagado;
                        }
                    }
                    $avanceNeto = round($avanceNeto, 2);
                    $avanceDetr = round($avanceDetr, 2);

                    $estadoCmp = EstadoComprobanteCarbon::resolver(
                        totalNeto: (float) $cmp->monto_neto,
                        montoDetraccion: (float) $cmp->monto_detraccion,
                        netoPagado: $avanceNeto,
                        detraccionPagada: $avanceDetr
                    );

                    DB::table('comprobante_compra_carbon')
                        ->where('id', $idComprobante)
                        ->update([
                            'avance_pago_neto' => $avanceNeto,
                            'avance_pago_detraccion' => $avanceDetr,
                            'estado' => $estadoCmp->value,
                        ]);

                    DB::table('carga_compra_carbon')
                        ->where('id_comprobante_compra_carbon', $idComprobante)
                        ->update([
                            'estado' => $estadoCmp === EstadoComprobanteCarbon::Pagado
                                ? EstadoCargaCompraCarbon::Pagado->value
                                : EstadoCargaCompraCarbon::EnLiquidacion->value,
                        ]);
                }
            } else {
                $transacciones = DB::table('transaccion_anticipo_proveedor')
                    ->where('id_pago_compra_carbon', $idPago)
                    ->get()
                    ->all();

                self::restituir_anticipos_proveedor($transacciones);

                DB::table('carga_compra_carbon')
                    ->where('id_pago_compra_carbon', $idPago)
                    ->update([
                        'id_pago_compra_carbon' => null,
                        'estado' => EstadoCargaCompraCarbon::EnLiquidacion->value,
                    ]);

                DB::table('pago_compra_carbon')->where('id', $idPago)->delete();
            }

            CompraCarbonData::recalcular_estado_compra($idCompra);
        });
    }

    /**
     * Edita un pago de transporte y recalcula los avances y estado del comprobante de flete.
     *
     * @param array<string, mixed> $d
     */
    public static function actualizar_pago_transporte(int $idCompra, int $idPago, array $d): void
    {
        DB::transaction(function () use ($idCompra, $idPago, $d) {
            self::validar_compra_modificable($idCompra);

            $pago = DB::table('pago_transporte_carbon')
                ->where('id', $idPago)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($pago === null) {
                throw new \RuntimeException('Pago de transporte no encontrado');
            }

            $idComprobante = (int) $pago->id_comprobante_transporte_carbon;
            $cmp = DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobante)
                ->lockForUpdate()
                ->first();
            if ($cmp === null) {
                throw new \RuntimeException('Comprobante de transporte asociado no encontrado');
            }

            $esDetraccion = array_key_exists('es_para_detraccion', $d)
                ? !empty($d['es_para_detraccion'])
                : !empty($pago->es_para_detraccion);
            $montoPagado = array_key_exists('monto_pagado', $d)
                ? round((float) $d['monto_pagado'], 2)
                : round((float) $pago->monto_pagado, 2);
            $medioPago = array_key_exists('medio_pago', $d)
                ? (string) $d['medio_pago']
                : (string) $pago->medio_pago;

            $otrosPagos = DB::table('pago_transporte_carbon')
                ->where('id_comprobante_transporte_carbon', $idComprobante)
                ->where('id', '<>', $idPago)
                ->get();

            $otrosNeto = 0.0;
            $otrosDetr = 0.0;
            foreach ($otrosPagos as $op) {
                if (!empty($op->es_para_detraccion)) {
                    $otrosDetr += (float) $op->monto_pagado;
                } else {
                    $otrosNeto += (float) $op->monto_pagado;
                }
            }
            $otrosNeto = round($otrosNeto, 2);
            $otrosDetr = round($otrosDetr, 2);

            $limite = $esDetraccion
                ? max(0.0, round((float) $cmp->monto_detraccion - $otrosDetr, 2))
                : max(0.0, round((float) $cmp->monto_neto - $otrosNeto, 2));

            if (round($montoPagado - $limite, 2) > 0.01) {
                throw new \RuntimeException(
                    'El monto a pagar supera el saldo disponible del comprobante de transporte (S/ ' . number_format($limite, 2) . ')'
                );
            }

            DB::table('pago_transporte_carbon')
                ->where('id', $idPago)
                ->update([
                    'id_cuenta_bancaria_empresa' => $medioPago === 'Efectivo'
                        ? null
                        : (isset($d['id_cuenta_bancaria_empresa']) && (int) $d['id_cuenta_bancaria_empresa'] > 0
                            ? (int) $d['id_cuenta_bancaria_empresa']
                            : $pago->id_cuenta_bancaria_empresa),
                    'id_cuenta_bancaria_transportista' => $medioPago === 'Efectivo'
                        ? null
                        : (array_key_exists('id_cuenta_bancaria_transportista', $d)
                            ? ((int) $d['id_cuenta_bancaria_transportista'] > 0 ? (int) $d['id_cuenta_bancaria_transportista'] : null)
                            : $pago->id_cuenta_bancaria_transportista),
                    'medio_pago' => $medioPago,
                    'numero_operacion' => array_key_exists('numero_operacion', $d)
                        ? ($d['numero_operacion'] !== '' ? $d['numero_operacion'] : null)
                        : $pago->numero_operacion,
                    'fecha_hora_pago' => array_key_exists('fecha_hora_pago', $d)
                        ? (string) $d['fecha_hora_pago']
                        : (string) $pago->fecha_hora_pago,
                    'es_para_detraccion' => $esDetraccion ? 1 : 0,
                    'monto_pagado' => $montoPagado,
                    'observacion' => array_key_exists('observacion', $d)
                        ? ($d['observacion'] !== '' ? $d['observacion'] : null)
                        : $pago->observacion,
                ]);

            $nuevoAvanceNeto = round($otrosNeto + ($esDetraccion ? 0.0 : $montoPagado), 2);
            $nuevoAvanceDetr = round($otrosDetr + ($esDetraccion ? $montoPagado : 0.0), 2);

            $estadoCmp = EstadoComprobanteCarbon::resolver(
                totalNeto: (float) $cmp->monto_neto,
                montoDetraccion: (float) $cmp->monto_detraccion,
                netoPagado: $nuevoAvanceNeto,
                detraccionPagada: $nuevoAvanceDetr
            );

            DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobante)
                ->update([
                    'avance_pago_neto' => $nuevoAvanceNeto,
                    'avance_pago_detraccion' => $nuevoAvanceDetr,
                    'estado' => $estadoCmp->value,
                ]);
        });
    }

    /**
     * Elimina un pago de transporte y recalcula los avances y estado del comprobante de flete.
     */
    public static function eliminar_pago_transporte(int $idCompra, int $idPago): void
    {
        DB::transaction(function () use ($idCompra, $idPago) {
            self::validar_compra_modificable($idCompra);

            $pago = DB::table('pago_transporte_carbon')
                ->where('id', $idPago)
                ->where('id_compra_carbon', $idCompra)
                ->lockForUpdate()
                ->first();

            if ($pago === null) {
                throw new \RuntimeException('Pago de transporte no encontrado');
            }

            $idComprobante = (int) $pago->id_comprobante_transporte_carbon;
            $cmp = DB::table('comprobante_transporte_carbon')
                ->where('id', $idComprobante)
                ->lockForUpdate()
                ->first();

            DB::table('pago_transporte_carbon')->where('id', $idPago)->delete();

            if ($cmp !== null) {
                $restantes = DB::table('pago_transporte_carbon')
                    ->where('id_comprobante_transporte_carbon', $idComprobante)
                    ->get();

                $avanceNeto = 0.0;
                $avanceDetr = 0.0;
                foreach ($restantes as $r) {
                    if (!empty($r->es_para_detraccion)) {
                        $avanceDetr += (float) $r->monto_pagado;
                    } else {
                        $avanceNeto += (float) $r->monto_pagado;
                    }
                }
                $avanceNeto = round($avanceNeto, 2);
                $avanceDetr = round($avanceDetr, 2);

                $estadoCmp = EstadoComprobanteCarbon::resolver(
                    totalNeto: (float) $cmp->monto_neto,
                    montoDetraccion: (float) $cmp->monto_detraccion,
                    netoPagado: $avanceNeto,
                    detraccionPagada: $avanceDetr
                );

                DB::table('comprobante_transporte_carbon')
                    ->where('id', $idComprobante)
                    ->update([
                        'avance_pago_neto' => $avanceNeto,
                        'avance_pago_detraccion' => $avanceDetr,
                        'estado' => $estadoCmp->value,
                    ]);
            }
        });
    }
}
