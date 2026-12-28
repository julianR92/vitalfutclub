<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pasarela PlacetoPay simulada con Http::fake(): sesiones, consultas, cobros
 * con token, invalidaciones y reversos, con resultados programables.
 */
trait SimulaPlacetoPay
{
    /** Estado que devolverá la consulta de la sesión de pago / tokenización. */
    protected $p2pEstadoSesion = 'PENDING';

    /**
     * Resultados de los próximos cobros con token (por defecto APPROVED).
     * Un rechazo puede llevar su propio código y texto: 'REJECTED:54' o
     * 'REJECTED:XX:Tarjeta robada'. Sin código usa $p2pCodigoRechazo.
     */
    protected $p2pColaCobros = [];

    /** Razón de la sesión rechazada. '?C' = el pagador la canceló (sin pago). null = 'PC'. */
    protected $p2pRazonSesion = null;

    /** true = la sesión de pago PENDING ya trae una transacción en validación (PSE). */
    protected $p2pPagoEnValidacion = false;

    /** true = el cobro con token no recibe respuesta (error 502). */
    protected $p2pCobroSinRespuesta = false;

    /** Cobros con token recibidos: [['reference' => ..., 'total' => ..., 'estado' => ...]] */
    protected $p2pCobros = [];

    /** Código con el que se rechazan los cobros. El sandbox real devuelve solo el código, sin texto. */
    protected $p2pCodigoRechazo = '51';

    protected $p2pInvalidaciones = 0;

    /** true = la pasarela no responde al invalidar un token (error 502). */
    protected $p2pInvalidacionSinRespuesta = false;

    /** Cuerpos recibidos, en orden: [['ruta' => '/api/collect', 'datos' => [...]]] */
    protected $p2pPeticiones = [];

    /** Si no es null, la pasarela devuelve esta referencia en vez de la recibida. */
    protected $p2pReferenciaDevuelta = null;

    protected $p2pReversos = 0;

    protected $p2pSesiones = [];

    protected $p2pSiguienteId = 5000;

    protected function simularPasarela(): void
    {
        Http::fake(function (Request $peticion) {
            $url = $peticion->url();
            $datos = $peticion->data();
            $this->p2pPeticiones[] = ['ruta' => (string) parse_url($url, PHP_URL_PATH), 'datos' => $datos];

            if (Str::endsWith($url, '/api/session')) {
                $id = ++$this->p2pSiguienteId;
                $this->p2pSesiones[$id] = [
                    'tipo' => isset($datos['subscription']) ? 'token' : 'pago',
                    'referencia' => $datos['subscription']['reference'] ?? $datos['payment']['reference'],
                    'total' => $datos['payment']['amount']['total'] ?? 0,
                ];

                return Http::response([
                    'status' => $this->p2pStatus('OK', 'PC'),
                    'requestId' => $id,
                    'processUrl' => "https://checkout.test.invalid/session/{$id}/abc",
                ]);
            }

            if (preg_match('#/api/session/(\d+)$#', $url, $m)) {
                return Http::response($this->p2pConsulta((int) $m[1]));
            }

            if (Str::endsWith($url, '/api/collect')) {
                if ($this->p2pCobroSinRespuesta) {
                    return Http::response('<html>Bad gateway</html>', 502);
                }

                $referencia = $datos['payment']['reference'];
                $total = $datos['payment']['amount']['total'];

                // Protección de duplicados de la pasarela: misma referencia = mismo resultado.
                foreach ($this->p2pCobros as $previo) {
                    if ($previo['reference'] === $referencia && $previo['total'] === $total) {
                        return Http::response($previo['respuesta']);
                    }
                }

                // 'REJECTED', 'REJECTED:54' o 'REJECTED:XX:Tarjeta robada'.
                $partes = explode(':', array_shift($this->p2pColaCobros) ?: 'APPROVED', 3);
                $estado = $partes[0];
                $codigo = $partes[1] ?? $this->p2pCodigoRechazo;
                // El sandbox real suele devolver solo el código, sin texto.
                $texto = $partes[2] ?? $codigo;
                $id = ++$this->p2pSiguienteId;
                $respuesta = [
                    'requestId' => $id,
                    'status' => $this->p2pStatus($estado, $estado === 'APPROVED' ? '00' : $codigo, $estado === 'REJECTED' ? $texto : 'ok'),
                    'payment' => $estado === 'PENDING' ? [] : [$this->p2pPago($estado, $this->p2pReferenciaDevuelta ?: $referencia, $total, $id, $codigo, $texto)],
                    'subscription' => null,
                ];

                $this->p2pCobros[] = ['reference' => $referencia, 'total' => $total, 'estado' => $estado, 'respuesta' => $respuesta, 'token' => $datos['instrument']['token']['token'] ?? null];
                $this->p2pSesiones[$id] = ['tipo' => 'collect', 'respuesta' => $respuesta];

                return Http::response($respuesta);
            }

            if (Str::endsWith($url, '/api/instrument/invalidate')) {
                if ($this->p2pInvalidacionSinRespuesta) {
                    return Http::response('<html>Bad gateway</html>', 502);
                }

                $this->p2pInvalidaciones++;

                return Http::response(['status' => $this->p2pStatus('APPROVED', '00')]);
            }

            if (Str::endsWith($url, '/api/transaction')) {
                $this->p2pReversos++;

                return Http::response([
                    'status' => $this->p2pStatus('APPROVED', '00'),
                    'payment' => [$this->p2pPago('APPROVED', 'REVERSO', 0, $datos['internalReference'])],
                ]);
            }

            return Http::response(['status' => $this->p2pStatus('FAILED', '404', 'Ruta no simulada')], 404);
        });
    }

    protected function p2pConsulta(int $id): array
    {
        $sesion = $this->p2pSesiones[$id] ?? null;

        if (! $sesion) {
            return ['requestId' => $id, 'status' => $this->p2pStatus('FAILED', '404', 'No existe')];
        }

        if ($sesion['tipo'] === 'collect') {
            return $sesion['respuesta'];
        }

        $estado = $this->p2pEstadoSesion;
        $respuesta = [
            'requestId' => $id,
            'status' => $this->p2pStatus(
                $estado,
                $estado === 'APPROVED' ? '00' : ($estado === 'REJECTED' && $this->p2pRazonSesion ? $this->p2pRazonSesion : 'PC'),
                $estado === 'REJECTED' ? 'La petición ha sido cancelada por el usuario' : 'ok'
            ),
            'request' => [$sesion['tipo'] === 'token' ? 'subscription' : 'payment' => ['reference' => $this->p2pReferenciaDevuelta ?: $sesion['referencia']]],
            'payment' => null,
            'subscription' => null,
        ];

        if ($sesion['tipo'] === 'pago' && $estado === 'PENDING' && $this->p2pPagoEnValidacion) {
            $respuesta['payment'] = [$this->p2pPago('PENDING', $sesion['referencia'], $sesion['total'], $id, 'PT', 'Pendiente de validación')];
        }

        // Una sesión cancelada por el pagador no llega a tener transacción.
        $cancelada = $estado === 'REJECTED' && $this->p2pRazonSesion === '?C';

        if ($sesion['tipo'] === 'pago' && in_array($estado, ['APPROVED', 'REJECTED'], true) && ! $cancelada) {
            $respuesta['payment'] = [$this->p2pPago($estado, $this->p2pReferenciaDevuelta ?: $sesion['referencia'], $sesion['total'], $id)];
        }

        if ($sesion['tipo'] === 'token' && $estado === 'APPROVED') {
            $respuesta['subscription'] = [
                'status' => $this->p2pStatus('OK', '00'),
                'type' => 'token',
                'instrument' => [
                    ['keyword' => 'token', 'value' => 'tok_'.$id.'_secreto', 'displayOn' => 'none'],
                    ['keyword' => 'subtoken', 'value' => '4111110000001111', 'displayOn' => 'none'],
                    ['keyword' => 'franchise', 'value' => 'visa', 'displayOn' => 'none'],
                    ['keyword' => 'franchiseName', 'value' => 'Visa', 'displayOn' => 'none'],
                    ['keyword' => 'issuerName', 'value' => 'Banco de Pruebas', 'displayOn' => 'none'],
                    ['keyword' => 'lastDigits', 'value' => '1111', 'displayOn' => 'none'],
                    ['keyword' => 'validUntil', 'value' => '2029-12-31', 'displayOn' => 'none'],
                ],
            ];
        }

        return $respuesta;
    }

    protected function p2pStatus(string $estado, string $razon = '00', string $mensaje = 'ok'): array
    {
        return ['status' => $estado, 'reason' => $razon, 'message' => $mensaje, 'date' => '2026-12-09T10:00:00-05:00'];
    }

    protected function p2pPago(string $estado, string $referencia, $total, int $interno, ?string $codigo = null, ?string $texto = null): array
    {
        $codigo = $codigo ?: $this->p2pCodigoRechazo;

        return [
            'status' => $this->p2pStatus($estado, $estado === 'APPROVED' ? '00' : $codigo, $estado === 'APPROVED' ? 'Aprobada' : ($texto ?: $codigo)),
            'internalReference' => $interno,
            'reference' => $referencia,
            'paymentMethod' => 'visa',
            'paymentMethodName' => 'Visa',
            'issuerName' => 'Banco de Pruebas',
            'amount' => ['from' => ['currency' => 'COP', 'total' => $total], 'to' => ['currency' => 'COP', 'total' => $total], 'factor' => 1],
            'authorization' => '999999',
            'receipt' => '123456',
            'refunded' => false,
            'processorFields' => [['keyword' => 'lastDigits', 'value' => '1111', 'displayOn' => 'none']],
        ];
    }

    /** Cuerpos recibidos en una ruta de la pasarela (p. ej. '/api/collect'). */
    protected function p2pCuerpos(string $ruta): array
    {
        return array_values(array_map(function ($peticion) {
            return $peticion['datos'];
        }, array_filter($this->p2pPeticiones, function ($peticion) use ($ruta) {
            return $peticion['ruta'] === $ruta;
        })));
    }

    /** Cuerpo de webhook firmado como lo haría la pasarela. */
    protected function p2pNotificacion(int $requestId, string $estado, string $referencia = 'REF', bool $sha256 = true): array
    {
        $fecha = '2026-12-09T10:00:00-05:00';
        $base = $requestId.$estado.$fecha.config('placetopay.secret_key');

        return [
            'status' => ['status' => $estado, 'reason' => '00', 'message' => 'ok', 'date' => $fecha],
            'requestId' => $requestId,
            'reference' => $referencia,
            'signature' => $sha256 ? 'sha256:'.hash('sha256', $base) : sha1($base),
        ];
    }
}
