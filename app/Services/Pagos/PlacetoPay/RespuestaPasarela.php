<?php

namespace App\Services\Pagos\PlacetoPay;

use App\Services\Pagos\Redactor;

/**
 * Respuesta de PlacetoPay ya decodificada, con accesos seguros a los campos
 * que usa el sistema. Sirve para crear sesión, consultar sesión, cobro con
 * token (collect), invalidación y reverso.
 */
class RespuestaPasarela
{
    const APROBADO = 'APPROVED';
    const RECHAZADO = 'REJECTED';
    const PENDIENTE = 'PENDING';
    const OK = 'OK';
    const FALLIDO = 'FAILED';
    const APROBADO_PARCIAL = 'APPROVED_PARTIAL';
    const PARCIAL_EXPIRADO = 'PARTIAL_EXPIRED';

    /** @var array */
    private $datos;

    /** @var int */
    private $httpStatus;

    public function __construct(array $datos, int $httpStatus = 200)
    {
        $this->datos = $datos;
        $this->httpStatus = $httpStatus;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** Estado general de la petición / sesión (status.status). */
    public function estado(): ?string
    {
        return $this->texto($this->datos['status']['status'] ?? null);
    }

    public function razon(): ?string
    {
        return $this->texto($this->datos['status']['reason'] ?? null);
    }

    public function mensaje(): ?string
    {
        return $this->texto($this->datos['status']['message'] ?? null);
    }

    public function fecha(): ?string
    {
        return $this->texto($this->datos['status']['date'] ?? null);
    }

    public function requestId(): ?int
    {
        $id = $this->datos['requestId'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    public function processUrl(): ?string
    {
        return $this->texto($this->datos['processUrl'] ?? null);
    }

    /** La petición se procesó (crear sesión devuelve OK). */
    public function esOk(): bool
    {
        return $this->estado() === self::OK;
    }

    public function estaAprobada(): bool
    {
        return $this->estado() === self::APROBADO;
    }

    public function estaRechazada(): bool
    {
        return in_array($this->estado(), [self::RECHAZADO, self::FALLIDO, self::PARCIAL_EXPIRADO], true);
    }

    /** Aún no hay un estado final: hay que volver a consultar. */
    public function estaPendiente(): bool
    {
        return ! $this->estaAprobada() && ! $this->estaRechazada();
    }

    /** Transacciones de pago de la sesión o del cobro. */
    public function pagos(): array
    {
        $pagos = $this->datos['payment'] ?? [];

        return is_array($pagos) ? array_values(array_filter($pagos, 'is_array')) : [];
    }

    /**
     * La transacción que define el resultado: la aprobada si existe; si no,
     * la última registrada.
     */
    public function pagoPrincipal(): ?array
    {
        $pagos = $this->pagos();

        if (empty($pagos)) {
            return null;
        }

        foreach ($pagos as $pago) {
            if (($pago['status']['status'] ?? null) === self::APROBADO) {
                return $pago;
            }
        }

        return $pagos[count($pagos) - 1];
    }

    /** Valor total efectivamente aprobado (suma de transacciones aprobadas). */
    public function totalAprobado(): float
    {
        $total = 0.0;

        foreach ($this->pagos() as $pago) {
            if (($pago['status']['status'] ?? null) === self::APROBADO) {
                $total += (float) ($pago['amount']['from']['total'] ?? 0);
            }
        }

        return $total;
    }

    /**
     * Datos resumidos del pago principal para guardar en transacciones_pago.
     */
    public function resumenPago(): array
    {
        $pago = $this->pagoPrincipal() ?: [];
        $ultimosDigitos = null;

        foreach (($pago['processorFields'] ?? []) as $campo) {
            if (is_array($campo) && ($campo['keyword'] ?? null) === 'lastDigits') {
                $ultimosDigitos = $this->texto($campo['value'] ?? null);
            }
        }

        return [
            'estado' => $this->texto($pago['status']['status'] ?? null),
            'razon' => $this->texto($pago['status']['reason'] ?? null),
            'mensaje' => $this->texto($pago['status']['message'] ?? null),
            'fecha' => $this->texto($pago['status']['date'] ?? null),
            'internal_reference' => isset($pago['internalReference']) && is_numeric($pago['internalReference'])
                ? (int) $pago['internalReference'] : null,
            'autorizacion' => $this->texto($pago['authorization'] ?? null),
            'recibo' => $this->texto($pago['receipt'] ?? null),
            'franquicia' => $this->texto($pago['paymentMethod'] ?? null),
            'franquicia_nombre' => $this->texto($pago['paymentMethodName'] ?? null),
            'banco' => $this->texto($pago['issuerName'] ?? null),
            'ultimos_digitos' => $ultimosDigitos ? substr(preg_replace('/\D+/', '', $ultimosDigitos), -4) : null,
        ];
    }

    /**
     * Código y texto del resultado tal como los envía la pasarela, sin
     * traducir: los del pago si existe; si no, los generales. Con ellos se
     * decide si un rechazo admite reintento (CodigosRechazo::esNoRecuperable).
     *
     * @return array ['razon' => ?string, 'mensaje' => ?string]
     */
    public function motivoCrudo(): array
    {
        $pago = $this->resumenPago();

        return [
            'razon' => $pago['razon'] ?: $this->razon(),
            'mensaje' => $pago['mensaje'] ?: $this->mensaje(),
        ];
    }

    /**
     * Referencia que la pasarela asocia al resultado: la del pago; si aún no
     * hay pago, la de la sesión (request.payment / request.subscription).
     * null si la respuesta no trae ninguna.
     */
    public function referenciaPago(): ?string
    {
        $pago = $this->pagoPrincipal() ?: [];
        $candidatas = [
            $pago['reference'] ?? null,
            $this->datos['request']['payment']['reference'] ?? null,
            $this->datos['request']['subscription']['reference'] ?? null,
        ];

        foreach ($candidatas as $referencia) {
            $referencia = $this->texto($referencia);

            if ($referencia !== null && trim($referencia) !== '') {
                return trim($referencia);
            }
        }

        return null;
    }

    /** Estado de la tokenización (subscription.status.status). */
    public function estadoSuscripcion(): ?string
    {
        return $this->texto($this->datos['subscription']['status']['status'] ?? null);
    }

    /**
     * Medio de pago tokenizado (subscription.instrument). Devuelve null si la
     * sesión no trae token.
     *
     * @return array|null [token, subtoken, franquicia, franquicia_nombre, banco, ultimos_digitos, valido_hasta]
     */
    public function instrumento(): ?array
    {
        $lista = $this->datos['subscription']['instrument'] ?? null;

        if (! is_array($lista)) {
            return null;
        }

        $mapa = [];
        foreach ($lista as $item) {
            if (is_array($item) && isset($item['keyword'])) {
                $mapa[(string) $item['keyword']] = $item['value'] ?? null;
            }
        }

        $token = $this->texto($mapa['token'] ?? null);

        if ($token === null || $token === '') {
            return null;
        }

        $ultimos = $this->texto($mapa['lastDigits'] ?? null);

        return [
            'token' => $token,
            'subtoken' => $this->texto($mapa['subtoken'] ?? null),
            'franquicia' => $this->texto($mapa['franchise'] ?? null),
            'franquicia_nombre' => $this->texto($mapa['franchiseName'] ?? null),
            'banco' => $this->texto($mapa['issuerName'] ?? null),
            'ultimos_digitos' => $ultimos ? substr(preg_replace('/\D+/', '', $ultimos), -4) : null,
            'valido_hasta' => $this->texto($mapa['validUntil'] ?? null),
        ];
    }

    /** Respuesta completa sin credenciales ni tokens, apta para guardar. */
    public function paraGuardar(): array
    {
        return Redactor::limpiar($this->datos);
    }

    private function texto($valor): ?string
    {
        return is_scalar($valor) ? (string) $valor : null;
    }
}
