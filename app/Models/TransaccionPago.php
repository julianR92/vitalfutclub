<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransaccionPago extends Model
{
    use HasFactory;

    protected $table = 'transacciones_pago';

    protected $fillable = [
        'referencia',
        'per_plan_id',
        'pasarela_id',
        'persona_id',
        'monto',
        'moneda',
        'estado',
        'tipo_transaccion',
        'metodo_pago',
        'request_data',
        'response_data',
        'referencia_externa',
        'fecha_aprobacion',
        'ip_address',
        'orden_id',
        'suscripcion_id',
        'suscripcion_cobro_id',
        'token_id',
        'operacion',
        'request_id',
        'internal_reference',
        'intento',
        'autorizacion',
        'franquicia',
        'banco',
        'ultimos_digitos',
        'estado_pasarela',
        'razon',
        'mensaje',
    ];

    // Operaciones contra la pasarela (columna `operacion`)
    const OP_SESION_PAGO = 'sesion_pago';   // sesión de pago único (redirección)
    const OP_SESION_TOKEN = 'sesion_token'; // sesión de tokenización (redirección)
    const OP_COLLECT = 'collect';           // cobro con token (servidor a servidor)
    const OP_INVALIDATE = 'invalidate';     // baja del token
    const OP_REVERSE = 'reverse';           // reverso de un cobro

    const ESTADO_ERROR = 'error';           // no hubo respuesta válida de la pasarela

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenPago::class, 'orden_id');
    }

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class, 'suscripcion_id');
    }

    public function cobro(): BelongsTo
    {
        return $this->belongsTo(SuscripcionCobro::class, 'suscripcion_cobro_id');
    }

    protected $casts = [
        'monto' => 'decimal:2',
        'request_data' => 'array',
        'response_data' => 'array',
        'fecha_aprobacion' => 'datetime',
    ];

    // Constantes para estados
    const ESTADO_PENDIENTE = 'pendiente';
    const ESTADO_APROBADO = 'aprobado';
    const ESTADO_RECHAZADO = 'rechazado';
    const ESTADO_CANCELADO = 'cancelado';
    const ESTADO_REEMBOLSADO = 'reembolsado';

    // Constantes para tipos
    const TIPO_COMPRA = 'compra';
    const TIPO_AUTORIZACION = 'autorizacion';
    const TIPO_REEMBOLSO = 'reembolso';
    const TIPO_ANULACION = 'anulacion';

    public function perPlan(): BelongsTo
    {
        return $this->belongsTo(PerPLanes::class, 'per_plan_id');
    }

    public function pasarela(): BelongsTo
    {
        return $this->belongsTo(PasarelaPago::class, 'pasarela_id');
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    public function scopeAprobadas($query)
    {
        return $query->where('estado', self::ESTADO_APROBADO);
    }

    public function scopePendientes($query)
    {
        return $query->where('estado', self::ESTADO_PENDIENTE);
    }

    public function scopeEntreFechas($query, $fechaInicio, $fechaFin)
    {
        return $query->whereBetween('created_at', [$fechaInicio, $fechaFin]);
    }

    /**
     * Verifica si la transacción está aprobada
     */
    public function isAprobada(): bool
    {
        return $this->estado === self::ESTADO_APROBADO;
    }

    /**
     * Verifica si la transacción está pendiente
     */
    public function isPendiente(): bool
    {
        return $this->estado === self::ESTADO_PENDIENTE;
    }
}
