<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ConsultarClienteRequest;
use App\Http\Requests\Api\CrearOrdenRequest;
use App\Models\OrdenPago;
use App\Services\Pagos\AuditoriaPagos;
use App\Services\Pagos\CheckoutException;
use App\Services\Pagos\CheckoutService;
use App\Services\Pagos\ComercioPresenter;
use App\Services\Pagos\OrdenPagoPresenter;
use App\Services\Pagos\ProcesadorPagos;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Compra de planes desde la landing (docs/API_PAGOS.md).
 *
 * Estos endpoints son alcanzables por cualquiera (el token de servicio de la
 * landing es público): no devuelven datos personales y todo valor se calcula
 * en el servidor.
 */
class CheckoutApiController extends Controller
{
    /**
     * POST /api/checkout/cliente
     * Paso 1 del checkout: ¿el documento existe y puede comprar?
     */
    public function cliente(ConsultarClienteRequest $request, CheckoutService $checkout): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $checkout->clientePorDocumento($request->validated()['documento']),
            ]);
        } catch (\Throwable $e) {
            return $this->errorInterno($e, 'consultar cliente');
        }
    }

    /**
     * POST /api/checkout/ordenes
     * Crea la orden y devuelve la URL de la pasarela a la que se redirige.
     */
    public function crearOrden(CrearOrdenRequest $request, CheckoutService $checkout): JsonResponse
    {
        $llave = (string) $request->header('Idempotency-Key', '');

        if (! preg_match('/^[A-Za-z0-9_\-]{16,80}$/', $llave)) {
            return response()->json([
                'success' => false,
                'code' => 'idempotencia_requerida',
                'message' => 'La cabecera Idempotency-Key es obligatoria (16 a 80 caracteres alfanuméricos).',
            ], 400);
        }

        AuditoriaPagos::contexto('web', $request->ip());

        try {
            $orden = $checkout->crearOrden($request->validated(), [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'idempotency_key' => $llave,
            ]);

            return response()->json([
                'success' => true,
                'data' => OrdenPagoPresenter::paraLanding($orden),
            ], 201);
        } catch (CheckoutException $e) {
            return response()->json(array_filter([
                'success' => false,
                'code' => $e->codigo,
                'message' => $e->getMessage(),
                'errors' => $e->errores ?: null,
            ], function ($valor) {
                return $valor !== null;
            }) + $e->extra, $e->httpStatus);
        } catch (\Throwable $e) {
            return $this->errorInterno($e, 'crear orden');
        }
    }

    /**
     * GET /api/checkout/ordenes/{uuid}
     * Estado de la orden para la página de resultado. Si aún no hay estado
     * final se consulta a la pasarela (con un mínimo de segundos entre
     * consultas para no saturarla).
     */
    public function estadoOrden(Request $request, string $uuid, ProcesadorPagos $procesador): JsonResponse
    {
        AuditoriaPagos::contexto('web', $request->ip());

        try {
            $orden = OrdenPago::where('uuid', $uuid)->first();

            if (! $orden) {
                return response()->json([
                    'success' => false,
                    'code' => 'orden_no_encontrada',
                    'message' => 'No encontramos la orden de pago.',
                ], 404);
            }

            $minimo = (int) config('pagos.consulta_min_segundos', 5);
            $puedeConsultar = ! $orden->ultima_consulta_at
                || $orden->ultima_consulta_at->lte(Carbon::now()->subSeconds($minimo));

            if ($orden->estaAbierta() && $orden->request_id && $puedeConsultar) {
                $orden = $procesador->resolverOrden($orden);
            }

            return response()->json([
                'success' => true,
                'data' => OrdenPagoPresenter::paraLanding($orden),
            ]);
        } catch (\Throwable $e) {
            return $this->errorInterno($e, 'consultar orden');
        }
    }

    /**
     * GET /api/comercio
     * Datos públicos del comercio (razón social, NIT, dirección, teléfono y
     * correo) para los textos legales, la página de resultado y los avisos
     * de pago pendiente. Salen de Panel → Empresa.
     */
    public function comercio(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => ComercioPresenter::paraLanding(),
            ]);
        } catch (\Throwable $e) {
            return $this->errorInterno($e, 'consultar los datos del comercio');
        }
    }

    private function errorInterno(\Throwable $e, string $accion): JsonResponse
    {
        Log::channel('pagos')->error('Error en checkout al '.$accion, [
            'error' => $e->getMessage(),
            'en' => $e->getFile().':'.$e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'code' => 'error_interno',
            'message' => 'Error interno del servidor al procesar la solicitud',
        ], 500);
    }
}
