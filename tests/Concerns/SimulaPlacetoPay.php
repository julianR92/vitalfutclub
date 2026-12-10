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

    /** Resultados de los próximos cobros con token (por defecto APPROVED). */
    protected $p2pColaCobros = [];

    /** true = el cobro con token no recibe respuesta (error 502). */
    protected $p2pCobroSinRespuesta = false;

    /** Cobros con token recibidos: [['reference' => ..., 'total' => ..., 'estado' => ...]] */
    protected $p2pCobros = [];

    /** Código con el que se rechazan los cobros. El sandbox real devuelve solo el código, sin texto. */
    protected $p2pCodigoRechazo = '51';

    protected $p2pInvalidaciones = 0;

    protected $p2pReversos = 0;

    protected $p2pSesiones = [];

    protected $p2pSiguienteId = 5000;

    protected function simularPasarela(): void
    {
        Http::fake(function (Request $peticion) {
            $url = $peticion->url();
            $datos = $peticion->data();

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

                $estado = array_shift($this->p2pColaCobros) ?: 'APPROVED';
                $id = ++$this->p2pSiguienteId;
                $respuesta = [
                    'requestId' => $id,
                    'status' => $this->p2pStatus($estado, $estado === 'APPROVED' ? '00' : $this->p2pCodigoRechazo, $estado === 'REJECTED' ? $this->p2pCodigoRechazo : 'ok'),
                    'payment' => $estado === 'PENDING' ? [] : [$this->p2pPago($estado, $referencia, $total, $id)],
                    'subscription' => null,
                ];

                $this->p2pCobros[] = ['reference' => $referencia, 'total' => $total, 'estado' => $estado, 'respuesta' => $respuesta, 'token' => $datos['instrument']['token']['token'] ?? null];
                $this->p2pSesiones[$id] = ['tipo' => 'collect', 'respuesta' => $respuesta];

                return Http::response($respuesta);
            }

            if (Str::endsWith($url, '/api/instrument/invalidate')) {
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
            'status' => $this->p2pStatus($estado, $estado === 'APPROVED' ? '00' : 'PC', $estado === 'REJECTED' ? 'Cancelada por el usuario' : 'ok'),
            'request' => ['payment' => ['reference' => $sesion['referencia']]],
            'payment' => null,
            'subscription' => null,
        ];

        if ($sesion['tipo'] === 'pago' && in_array($estado, ['APPROVED', 'REJECTED'], true)) {
            $respuesta['payment'] = [$this->p2pPago($estado, $sesion['referencia'], $sesion['total'], $id)];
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

    protected function p2pPago(string $estado, string $referencia, $total, int $interno): array
    {
        return [
            'status' => $this->p2pStatus($estado, $estado === 'APPROVED' ? '00' : $this->p2pCodigoRechazo, $estado === 'APPROVED' ? 'Aprobada' : $this->p2pCodigoRechazo),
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
