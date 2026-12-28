<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrdenPago;
use App\Models\PagoAuditoria;
use App\Models\SuscripcionCobro;
use App\Models\TransaccionPago;
use App\Models\WebhookPasarela;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\PlacetoPay\PlacetoPayClient;
use App\Services\Pagos\ProcesadorPagos;
use App\Services\Pagos\RegistroTransacciones;
use App\Services\Pagos\SuscripcionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/webhooks/placetopay
 *
 * Notificación asíncrona de PlacetoPay. Es pública, así que:
 *  1. se valida la firma con el secret_key;
 *  2. el cuerpo NO decide nada: solo indica qué sesión consultar, y su
 *     `reference` debe ser la de la operación guardada para ese requestId;
 *  3. responde rápido con 200 (la pasarela no reintenta); si algo falla
 *     aquí, la sonda (pagos:sonda) lo resuelve después.
 */
class PlacetoPayWebhookController extends Controller
{
    public function recibir(
        Request $request,
        PlacetoPayClient $pasarela,
        ProcesadorPagos $procesador,
        SuscripcionService $suscripciones,
        RegistroTransacciones $transacciones
    ): JsonResponse {
        AuditoriaPagos::contexto('webhook', $request->ip());

        if (strlen((string) $request->getContent()) > 10240) {
            return response()->json(['success' => false, 'message' => 'Cuerpo demasiado grande'], 413);
        }

        $datos = $request->json()->all();
        $datos = is_array($datos) ? $datos : [];

        $requestId = is_scalar($datos['requestId'] ?? null) && ctype_digit((string) $datos['requestId'])
            ? (int) $datos['requestId'] : null;
        $estado = is_array($datos['status'] ?? null) && is_string($datos['status']['status'] ?? null)
            ? mb_substr($datos['status']['status'], 0, 30) : null;
        $referencia = is_scalar($datos['reference'] ?? null) ? mb_substr((string) $datos['reference'], 0, 100) : null;

        $firmaValida = $requestId !== null && $pasarela->firmaValida($datos);

        $registro = WebhookPasarela::create([
            'pasarela_id' => $transacciones->pasarelaId(),
            'request_id' => $requestId,
            'referencia' => $referencia,
            'estado_notificado' => $estado,
            'payload' => [
                'requestId' => $requestId,
                'reference' => $referencia,
                'status' => [
                    'status' => $estado,
                    'reason' => is_scalar($datos['status']['reason'] ?? null) ? mb_substr((string) $datos['status']['reason'], 0, 20) : null,
                    'date' => is_scalar($datos['status']['date'] ?? null) ? mb_substr((string) $datos['status']['date'], 0, 40) : null,
                ],
            ],
            'firma_valida' => $firmaValida,
            'ip' => $request->ip(),
        ]);

        if (! $firmaValida) {
            Log::channel('pagos')->warning('Webhook con firma inválida', ['request_id' => $requestId, 'ip' => $request->ip()]);
            $registro->forceFill(['resultado' => 'firma inválida'])->save();

            return response()->json(['success' => false, 'message' => 'Firma inválida'], 401);
        }

        try {
            $resultado = $this->procesar($requestId, $referencia, $procesador, $suscripciones, $transacciones);
        } catch (\Throwable $e) {
            Log::channel('pagos')->error('Error procesando webhook', ['request_id' => $requestId, 'error' => $e->getMessage()]);
            $resultado = 'error: se resolverá con la sonda';
        }

        $registro->forceFill([
            'procesado' => strpos($resultado, 'error') !== 0,
            'procesado_at' => Carbon::now(),
            'resultado' => mb_substr($resultado, 0, 255),
        ])->save();

        return response()->json(['success' => true]);
    }

    /** Busca a qué corresponde el requestId y lo resuelve consultando la pasarela. */
    private function procesar(int $requestId, ?string $referencia, ProcesadorPagos $procesador, SuscripcionService $suscripciones, RegistroTransacciones $transacciones): string
    {
        $orden = OrdenPago::where('request_id', $requestId)->first();

        if ($orden) {
            if (! $this->referenciaCoincide($referencia, (string) $orden->referencia, 'orden', (int) $orden->id, $requestId, $transacciones)) {
                return 'referencia no coincide: no se procesa (orden '.$orden->id.')';
            }

            $orden = $procesador->resolverOrden($orden);

            return 'orden '.$orden->id.' => '.$orden->estado;
        }

        $transaccion = TransaccionPago::where('request_id', $requestId)
            ->where('operacion', TransaccionPago::OP_COLLECT)
            ->orderByDesc('id')
            ->first();

        if ($transaccion && $transaccion->orden_id && ($orden = OrdenPago::find($transaccion->orden_id))) {
            if (! $this->referenciaCoincide($referencia, (string) $transaccion->referencia, 'orden', (int) $orden->id, $requestId, $transacciones)) {
                return 'referencia no coincide: no se procesa (orden '.$orden->id.')';
            }

            $orden = $procesador->resolverOrden($orden);

            return 'orden '.$orden->id.' (primer cobro) => '.$orden->estado;
        }

        if ($transaccion && $transaccion->suscripcion_cobro_id && ($cobro = SuscripcionCobro::find($transaccion->suscripcion_cobro_id))) {
            if (! $this->referenciaCoincide($referencia, (string) $transaccion->referencia, 'cobro', (int) $cobro->id, $requestId, $transacciones)) {
                return 'referencia no coincide: no se procesa (cobro '.$cobro->id.')';
            }

            $cobro = $suscripciones->resolverCobroEnProceso($cobro);

            return 'cobro '.$cobro->id.' => '.$cobro->estado;
        }

        return 'sin coincidencia';
    }

    /**
     * La notificación debe traer la misma referencia que se guardó para ese
     * requestId. Si trae otra no se procesa (la sonda consultará la pasarela
     * por su cuenta), se audita y se avisa a administración una sola vez.
     * Una notificación sin referencia no se puede comparar y se acepta.
     */
    private function referenciaCoincide(?string $recibida, string $esperada, string $entidad, int $entidadId, int $requestId, RegistroTransacciones $transacciones): bool
    {
        if ($recibida === null || trim($recibida) === '' || trim($recibida) === $esperada) {
            return true;
        }

        $yaReportada = PagoAuditoria::where('entidad_tipo', $entidad)->where('entidad_id', $entidadId)
            ->where('evento', 'referencia_no_coincide')->exists();

        if (! $yaReportada) {
            $transacciones->reportarReferenciaDistinta($entidad, $entidadId, $esperada, $recibida, $requestId, 'notificación (webhook) de la pasarela');
        }

        return false;
    }
}
