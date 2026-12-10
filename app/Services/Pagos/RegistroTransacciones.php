<?php

namespace App\Services\Pagos;

use App\Models\PasarelaPago;
use App\Models\TransaccionPago;
use App\Services\Pagos\PlacetoPay\RespuestaPasarela;
use Carbon\Carbon;

/**
 * Persistencia de cada operación con la pasarela en transacciones_pago.
 * Una fila = una petición (sesión, cobro con token, invalidación, reverso);
 * cada intento de cobro tiene su propia referencia y su propia fila.
 */
class RegistroTransacciones
{
    /** @var int|null */
    private $pasarelaId;

    public function pasarelaId(): int
    {
        if ($this->pasarelaId === null) {
            $this->pasarelaId = (int) PasarelaPago::firstOrCreate(
                ['codigo' => config('placetopay.codigo')],
                ['nombre' => 'PlacetoPay', 'activo' => 1]
            )->id;
        }

        return $this->pasarelaId;
    }

    /**
     * Abre (o recupera, si ya existía por un reintento tras una caída) la
     * transacción identificada por su referencia única.
     */
    public function abrir(string $referencia, array $atributos): TransaccionPago
    {
        $tipos = [
            TransaccionPago::OP_SESION_TOKEN => TransaccionPago::TIPO_AUTORIZACION,
            TransaccionPago::OP_INVALIDATE => TransaccionPago::TIPO_ANULACION,
            TransaccionPago::OP_REVERSE => TransaccionPago::TIPO_REEMBOLSO,
        ];

        $operacion = $atributos['operacion'] ?? TransaccionPago::OP_SESION_PAGO;

        return TransaccionPago::firstOrCreate(['referencia' => $referencia], array_merge([
            'pasarela_id' => $this->pasarelaId(),
            'moneda' => config('placetopay.moneda', 'COP'),
            'monto' => 0,
            'estado' => TransaccionPago::ESTADO_PENDIENTE,
            'tipo_transaccion' => $tipos[$operacion] ?? TransaccionPago::TIPO_COMPRA,
            'operacion' => $operacion,
            'intento' => 1,
        ], $atributos, [
            'request_data' => Redactor::limpiar($atributos['request_data'] ?? null),
        ]));
    }

    /**
     * Vuelca en la transacción el resultado devuelto por la pasarela.
     * El estado final lo define el estado general de la respuesta.
     */
    public function aplicarRespuesta(TransaccionPago $transaccion, RespuestaPasarela $respuesta): TransaccionPago
    {
        $pago = $respuesta->resumenPago();

        if ($respuesta->estaAprobada() || ($transaccion->operacion === TransaccionPago::OP_INVALIDATE && $respuesta->esOk())) {
            $estado = TransaccionPago::ESTADO_APROBADO;
        } elseif ($respuesta->estaRechazada()) {
            $estado = TransaccionPago::ESTADO_RECHAZADO;
        } else {
            $estado = TransaccionPago::ESTADO_PENDIENTE;
        }

        $transaccion->estado = $estado;
        $transaccion->estado_pasarela = $respuesta->estado();
        $transaccion->razon = mb_substr((string) ($pago['razon'] ?: $respuesta->razon()), 0, 20) ?: null;
        $transaccion->mensaje = mb_substr((string) ($pago['mensaje'] ?: $respuesta->mensaje()), 0, 255) ?: null;

        // Rechazo de un cobro: la pasarela suele devolver solo el código ("51").
        // Se guarda un mensaje claro; el código queda en `razon`. Los rechazos de
        // la sesión (cancelada, vencida) ya traen su propio texto y pasan igual.
        if ($estado === TransaccionPago::ESTADO_RECHAZADO) {
            $transaccion->mensaje = mb_substr(CodigosRechazo::describir($transaccion->razon, $transaccion->mensaje), 0, 255);
        }
        $transaccion->request_id = $respuesta->requestId() ?: $transaccion->request_id;
        $transaccion->referencia_externa = $transaccion->request_id ? (string) $transaccion->request_id : $transaccion->referencia_externa;
        $transaccion->internal_reference = $pago['internal_reference'] ?: $transaccion->internal_reference;
        $transaccion->autorizacion = $pago['autorizacion'] ? mb_substr($pago['autorizacion'], 0, 30) : $transaccion->autorizacion;
        $transaccion->franquicia = $pago['franquicia'] ? mb_substr($pago['franquicia'], 0, 30) : $transaccion->franquicia;
        $transaccion->metodo_pago = $pago['franquicia_nombre'] ? mb_substr($pago['franquicia_nombre'], 0, 50) : $transaccion->metodo_pago;
        $transaccion->banco = $pago['banco'] ? mb_substr($pago['banco'], 0, 120) : $transaccion->banco;
        $transaccion->ultimos_digitos = $pago['ultimos_digitos'] ?: $transaccion->ultimos_digitos;
        $transaccion->response_data = $respuesta->paraGuardar();

        if ($estado === TransaccionPago::ESTADO_APROBADO && ! $transaccion->fecha_aprobacion) {
            $transaccion->fecha_aprobacion = Carbon::now();
        }

        $transaccion->save();

        return $transaccion;
    }

    /** La pasarela no respondió: el resultado real se desconoce. */
    public function marcarSinRespuesta(TransaccionPago $transaccion, string $mensaje): TransaccionPago
    {
        $transaccion->estado = TransaccionPago::ESTADO_ERROR;
        $transaccion->mensaje = mb_substr($mensaje, 0, 255);
        $transaccion->save();

        return $transaccion;
    }
}
