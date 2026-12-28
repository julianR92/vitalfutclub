<?php

namespace App\Services\Pagos\PlacetoPay;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP de PlacetoPay Webcheckout. Es el ÚNICO punto del sistema que
 * conoce el secret_key y que habla con la pasarela.
 *
 * Referencia: https://docs.placetopay.dev/checkout
 */
class PlacetoPayClient
{
    /** Valores que la pasarela admite en metadata.initiatorIndicator. */
    const INDICADORES = [
        'AGENT',
        'CARDHOLDER_COF',
        'CARDHOLDER_RECURRING_VARIABLE_AMOUNT',
        'CARDHOLDER_RECURRING_FIXED_AMOUNT',
        'CARDHOLDER_WITH_INSTALLMENTS',
        'MERCHANT_COF',
        'MERCHANT_RECURRING_VARIABLE_AMOUNT',
        'MERCHANT_RECURRING_FIXED_AMOUNT',
        'MERCHANT_WITH_INSTALLMENTS',
    ];

    /** Referencia de pago que exige la certificación: alfanumérica, máximo 32. */
    const PATRON_REFERENCIA = '/^[A-Za-z0-9]{1,32}$/';

    /** @var array */
    private $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?: (array) config('placetopay');
    }

    /* ---------------------------------------------------------------------
     | Operaciones
     | ------------------------------------------------------------------ */

    /**
     * Sesión de pago único: el pagador es redirigido a processUrl.
     *
     * $datos: referencia, descripcion, total, pagador (persona), return_url,
     *         cancel_url, ip, user_agent, expira (Carbon), items?, campos?,
     *         iniciador? (metadata.initiatorIndicator)
     */
    public function crearSesionPago(array $datos): RespuestaPasarela
    {
        $pago = [
            'reference' => $this->referencia($datos['referencia']),
            'description' => $this->recortar($datos['descripcion'] ?? '', 250),
            'amount' => $this->monto($datos['total']),
            'allowPartial' => false,
        ];

        if (! empty($datos['items'])) {
            $pago['items'] = $datos['items'];
        }

        return $this->enviar('sesion_pago', '/api/session', $this->cuerpoSesion($datos) + ['payment' => $pago], $datos['referencia']);
    }

    /**
     * Sesión de tokenización: el pagador inscribe su tarjeta y la pasarela
     * devuelve un token para cobros posteriores (débito automático).
     */
    public function crearSesionSuscripcion(array $datos): RespuestaPasarela
    {
        $suscripcion = [
            'reference' => $this->referencia($datos['referencia']),
            'description' => $this->recortar($datos['descripcion'] ?? '', 250),
        ];

        return $this->enviar('sesion_token', '/api/session', $this->cuerpoSesion($datos) + ['subscription' => $suscripcion], $datos['referencia']);
    }

    /** Estado actual de una sesión (pago único o tokenización). */
    public function consultarSesion(int $requestId): RespuestaPasarela
    {
        return $this->enviar('consulta', '/api/session/'.$requestId, [], 'requestId '.$requestId);
    }

    /**
     * Cobro con tarjeta tokenizada, de servidor a servidor.
     *
     * $datos: token, referencia, descripcion, total, pagador (persona),
     *         ip?, user_agent?, iniciador? (metadata.initiatorIndicator)
     *
     * La pasarela no repite el cargo si recibe la misma referencia, total y
     * moneda dentro de 24 horas: ante un error de red se debe reenviar la
     * MISMA referencia, nunca una nueva.
     */
    public function cobrarConToken(array $datos): RespuestaPasarela
    {
        $cuerpo = [
            'locale' => $this->config['locale'] ?? 'es_CO',
            'payer' => $this->persona($datos['pagador'] ?? []),
            'payment' => [
                'reference' => $this->referencia($datos['referencia']),
                'description' => $this->recortar($datos['descripcion'] ?? '', 250),
                'amount' => $this->monto($datos['total']),
            ],
            'instrument' => ['token' => ['token' => (string) $datos['token']]],
            'ipAddress' => $this->ip($datos['ip'] ?? null),
            'userAgent' => $this->recortar(($datos['user_agent'] ?? null) ?: ($this->config['user_agent_servidor'] ?? 'VitalFut-Core'), 255),
        ] + $this->metadata($datos);

        return $this->enviar('collect', '/api/collect', $cuerpo, $datos['referencia']);
    }

    /** Da de baja un token: no podrá volver a usarse para cobrar. */
    public function invalidarToken(string $token): RespuestaPasarela
    {
        $cuerpo = [
            'locale' => $this->config['locale'] ?? 'es_CO',
            'instrument' => ['token' => ['token' => $token]],
        ];

        return $this->enviar('invalidate', '/api/instrument/invalidate', $cuerpo, 'token');
    }

    /** Reversa (reembolsa) una transacción aprobada por su internalReference. */
    public function reversar(int $internalReference): RespuestaPasarela
    {
        $cuerpo = ['internalReference' => $internalReference, 'action' => 'reverse'];

        return $this->enviar('reverse', '/api/transaction', $cuerpo, 'internalReference '.$internalReference);
    }

    /* ---------------------------------------------------------------------
     | Indicador MIT / CIT
     | ------------------------------------------------------------------ */

    /**
     * Indicador configurado para una operación (placetopay.indicadores):
     * sesion_suscripcion, primer_cobro, cobro_recurrente o sesion_pago.
     * null = esa operación no lo envía.
     *
     * Quien inicia un cobro lo pide ANTES de cambiar nada: un valor mal
     * configurado debe detener la operación, no dejarla a medias.
     *
     * @throws \InvalidArgumentException si el valor configurado no es admitido
     */
    public function indicador(string $operacion): ?string
    {
        return $this->indicadorValido($this->config['indicadores'][$operacion] ?? null, 'placetopay.indicadores.'.$operacion);
    }

    /** @throws \InvalidArgumentException */
    private function indicadorValido($valor, string $origen): ?string
    {
        $valor = strtoupper(trim((string) $valor));

        if ($valor === '') {
            return null;
        }

        if (! in_array($valor, self::INDICADORES, true)) {
            // La pasarela rechaza cualquier valor fuera de su lista.
            throw new \InvalidArgumentException('Indicador de iniciador no admitido por la pasarela en '.$origen.': "'.$valor.'".');
        }

        return $valor;
    }

    /** `metadata` va en la raíz de la petición, al nivel de `auth` y `payment`. */
    private function metadata(array $datos): array
    {
        $indicador = $this->indicadorValido($datos['iniciador'] ?? null, 'la petición');

        return $indicador === null ? [] : ['metadata' => ['initiatorIndicator' => $indicador]];
    }

    /**
     * @throws \InvalidArgumentException si la referencia no es alfanumérica de 1 a 32 caracteres
     */
    private function referencia($referencia): string
    {
        $referencia = (string) $referencia;

        if (preg_match(self::PATRON_REFERENCIA, $referencia) !== 1) {
            throw new \InvalidArgumentException('Referencia de pago no válida para la pasarela (alfanumérica, máximo 32): "'.$referencia.'".');
        }

        return $referencia;
    }

    /* ---------------------------------------------------------------------
     | Webhook
     | ------------------------------------------------------------------ */

    /**
     * Valida la firma de una notificación:
     * sha256(requestId + status.status + status.date + secretKey), con prefijo
     * "sha256:". Sin prefijo es SHA-1 (formato en desuso de la pasarela).
     */
    public function firmaValida(array $notificacion): bool
    {
        $firma = $notificacion['signature'] ?? null;
        $requestId = $notificacion['requestId'] ?? null;
        $estado = $notificacion['status']['status'] ?? null;
        $fecha = $notificacion['status']['date'] ?? null;

        if (! is_string($firma) || $firma === '' || ! is_scalar($requestId) || ! is_string($estado) || ! is_string($fecha)) {
            return false;
        }

        $base = $requestId.$estado.$fecha.$this->secretKey();

        if (strpos($firma, 'sha256:') === 0) {
            return hash_equals(hash('sha256', $base), substr($firma, 7));
        }

        if (empty($this->config['aceptar_firma_sha1'])) {
            return false;
        }

        return hash_equals(sha1($base), $firma);
    }

    /** true si la URL de pago pertenece a un host autorizado de la pasarela. */
    public function processUrlPermitida(?string $url): bool
    {
        if (! is_string($url) || $url === '') {
            return false;
        }

        $partes = parse_url($url);

        if (($partes['scheme'] ?? '') !== 'https' || empty($partes['host'])) {
            return false;
        }

        $permitidos = $this->config['hosts_process_url'] ?? [];
        if (empty($permitidos)) {
            $permitidos = [parse_url((string) ($this->config['base_url'] ?? ''), PHP_URL_HOST)];
        }

        return in_array(strtolower($partes['host']), array_map('strtolower', array_filter($permitidos)), true);
    }

    /* ---------------------------------------------------------------------
     | Internos
     | ------------------------------------------------------------------ */

    /**
     * Credenciales por petición (WS-Security UsernameToken):
     * tranKey = base64(sha256(nonce + seed + secretKey, binario)).
     */
    public function auth(): array
    {
        $nonce = bin2hex(random_bytes(16));
        $seed = Carbon::now()->toIso8601String();

        return [
            'login' => (string) ($this->config['login'] ?? ''),
            'tranKey' => base64_encode(hash('sha256', $nonce.$seed.$this->secretKey(), true)),
            'nonce' => base64_encode($nonce),
            'seed' => $seed,
        ];
    }

    private function secretKey(): string
    {
        return (string) ($this->config['secret_key'] ?? '');
    }

    private function cuerpoSesion(array $datos): array
    {
        /** @var Carbon $expira */
        $expira = $datos['expira'] ?? Carbon::now()->addMinutes((int) ($this->config['expiracion_minutos'] ?? 20));

        $cuerpo = [
            'locale' => $this->config['locale'] ?? 'es_CO',
            'buyer' => $this->persona($datos['pagador'] ?? []),
            'expiration' => $expira->toIso8601String(),
            'returnUrl' => (string) $datos['return_url'],
            'ipAddress' => $this->ip($datos['ip'] ?? null),
            'userAgent' => $this->recortar($datos['user_agent'] ?? 'Desconocido', 255),
        ];

        if (! empty($datos['cancel_url'])) {
            $cuerpo['cancelUrl'] = (string) $datos['cancel_url'];
        }

        if (! empty($datos['campos'])) {
            $cuerpo['fields'] = $datos['campos'];
        }

        return $cuerpo + $this->metadata($datos);
    }

    /** Persona en el formato de la pasarela; omite los campos vacíos. */
    private function persona(array $p): array
    {
        $persona = [
            'document' => isset($p['documento']) ? (string) $p['documento'] : null,
            'documentType' => $p['tipo_documento'] ?? null,
            'name' => isset($p['nombres']) ? $this->recortar($p['nombres'], 60) : null,
            'surname' => isset($p['apellidos']) ? $this->recortar($p['apellidos'], 60) : null,
            'email' => $p['correo'] ?? null,
            'mobile' => $this->celular($p['telefono'] ?? null),
        ];

        return array_filter($persona, function ($valor) {
            return $valor !== null && $valor !== '';
        });
    }

    /** Celular colombiano en formato internacional; null si no es reconocible. */
    private function celular(?string $telefono): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $telefono);

        if (strlen($digitos) === 12 && strpos($digitos, '57') === 0) {
            $digitos = substr($digitos, 2);
        }

        return (strlen($digitos) === 10 && $digitos[0] === '3') ? '+57'.$digitos : null;
    }

    private function monto($total): array
    {
        return [
            'currency' => $this->config['moneda'] ?? 'COP',
            'total' => (int) $total,
        ];
    }

    private function ip(?string $ip): string
    {
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string) ($this->config['ip_servidor'] ?? '127.0.0.1');
    }

    private function recortar($texto, int $maximo): string
    {
        return mb_substr(trim((string) $texto), 0, $maximo);
    }

    /**
     * Envía la petición firmada y devuelve la respuesta decodificada.
     *
     * @throws PlacetoPayException si no hay una respuesta utilizable
     */
    private function enviar(string $operacion, string $ruta, array $cuerpo, string $referencia): RespuestaPasarela
    {
        $base = (string) ($this->config['base_url'] ?? '');

        if ($base === '' || empty($this->config['login']) || $this->secretKey() === '') {
            throw new PlacetoPayException('La pasarela de pagos no está configurada (PLACETOPAY_BASE_URL, PLACETOPAY_LOGIN, PLACETOPAY_SECRET_KEY).');
        }

        $inicio = microtime(true);
        $contexto = ['operacion' => $operacion, 'referencia' => $referencia];

        // Evidencia del indicador MIT/CIT: se lee del cuerpo que realmente se
        // envía, no de la configuración. Las operaciones sin indicador
        // (consulta, invalidate, reverse) no llevan el campo.
        if (isset($cuerpo['metadata']['initiatorIndicator'])) {
            $contexto['initiatorIndicator'] = $cuerpo['metadata']['initiatorIndicator'];
        }

        try {
            $respuesta = Http::timeout((int) ($this->config['timeout'] ?? 20))
                ->withOptions(['connect_timeout' => (int) ($this->config['connect_timeout'] ?? 8)])
                ->acceptJson()
                ->asJson()
                ->post($base.$ruta, ['auth' => $this->auth()] + $cuerpo);
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('PlacetoPay sin respuesta', $contexto + [
                'error' => get_class($e),
                'ms' => (int) round((microtime(true) - $inicio) * 1000),
            ]);

            throw new PlacetoPayException('No hubo respuesta de la pasarela de pagos.', null, null, $e);
        }

        $http = $respuesta->status();
        $datos = $respuesta->json();
        $contexto += [
            'http' => $http,
            'ms' => (int) round((microtime(true) - $inicio) * 1000),
            'estado' => is_array($datos) ? ($datos['status']['status'] ?? null) : null,
            'razon' => is_array($datos) ? ($datos['status']['reason'] ?? null) : null,
            'request_id' => is_array($datos) ? ($datos['requestId'] ?? null) : null,
        ];

        if (! is_array($datos) || ! isset($datos['status']) || ! is_array($datos['status'])) {
            Log::channel('pagos')->error('PlacetoPay respuesta no reconocida', $contexto);

            throw new PlacetoPayException('La pasarela de pagos devolvió una respuesta no reconocida.', $http);
        }

        if ($http === 401 || $http >= 500) {
            Log::channel('pagos')->error('PlacetoPay rechazó la petición', $contexto + [
                'mensaje' => $datos['status']['message'] ?? null,
            ]);

            throw new PlacetoPayException(
                $http === 401 ? 'La pasarela rechazó las credenciales del comercio.' : 'La pasarela de pagos no está disponible.',
                $http,
                is_scalar($datos['status']['reason'] ?? null) ? (string) $datos['status']['reason'] : null
            );
        }

        Log::channel('pagos')->info('PlacetoPay '.$operacion, $contexto);

        return new RespuestaPasarela($datos, $http);
    }
}
