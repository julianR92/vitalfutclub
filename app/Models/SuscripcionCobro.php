<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un cobro programado de una suscripción (mensualidad, seguro o multa).
 * Cada intento contra la pasarela queda en transacciones_pago.
 */
class SuscripcionCobro extends Model
{
    protected $table = 'suscripcion_cobros';

    const CONCEPTO_MENSUALIDAD = 'mensualidad';
    const CONCEPTO_SEGURO = 'seguro';
    const CONCEPTO_MULTA = 'multa';

    const ESTADO_PROGRAMADO = 'programado';
    const ESTADO_EN_PROCESO = 'en_proceso'; // intento enviado, sin respuesta final
    const ESTADO_APROBADO = 'aprobado';
    const ESTADO_FALLIDO = 'fallido';       // FINAL: agotó los intentos o el rechazo no admite reintento
    const ESTADO_CANCELADO = 'cancelado';

    /**
     * Estados en los que el cobro todavía se debe (se puede cobrar o recibir
     * el pago). "fallido" ya no lo es: al fallar de forma definitiva se
     * invalida la tarjeta y el débito termina (certificación de la pasarela).
     */
    const ESTADOS_PENDIENTES = [self::ESTADO_PROGRAMADO];

    const MEDIO_TARJETA = 'tarjeta';

    /** Medios con los que se puede recibir un pago en la sede. */
    const MEDIOS_MANUALES = [
        'efectivo' => 'Efectivo',
        'transferencia' => 'Transferencia / Nequi / Daviplata',
        'datafono' => 'Datáfono',
        'otro' => 'Otro',
    ];

    protected $fillable = [
        'suscripcion_id', 'concepto', 'numero_ciclo', 'periodo_desde', 'periodo_hasta',
        'monto', 'monto_original', 'descuento_motivo', 'descuento_por', 'descuento_at',
        'fecha_programada', 'estado', 'intentos', 'proximo_intento',
        'ultimo_intento_at', 'per_plan_id', 'transaccion_id', 'aprobado_at',
        'medio_pago', 'pago_referencia', 'pago_observacion', 'pago_registrado_por', 'mensaje',
    ];

    protected $casts = [
        'numero_ciclo' => 'integer',
        'monto' => 'integer',
        'monto_original' => 'integer',
        'intentos' => 'integer',
        'periodo_desde' => 'date',
        'periodo_hasta' => 'date',
        'fecha_programada' => 'date',
        'proximo_intento' => 'date',
        'ultimo_intento_at' => 'datetime',
        'aprobado_at' => 'datetime',
        'descuento_at' => 'datetime',
    ];

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class, 'suscripcion_id');
    }

    public function perPlan(): BelongsTo
    {
        return $this->belongsTo(PerPLanes::class, 'per_plan_id');
    }

    public function transacciones(): HasMany
    {
        return $this->hasMany(TransaccionPago::class, 'suscripcion_cobro_id');
    }

    /** Usuario del panel que aplicó el descuento. */
    public function descuentoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'descuento_por');
    }

    /** Usuario del panel que registró el pago recibido en sede. */
    public function pagoRegistradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pago_registrado_por');
    }

    /** Cobros que el cron debe intentar en la fecha dada. */
    public function scopeExigibles($query, $fecha)
    {
        return $query->where('estado', self::ESTADO_PROGRAMADO)
            ->where(function ($q) use ($fecha) {
                $q->where(function ($q2) use ($fecha) {
                    $q2->whereNull('proximo_intento')->whereDate('fecha_programada', '<=', $fecha);
                })->orWhereDate('proximo_intento', '<=', $fecha);
            });
    }

    public function esMensualidad(): bool
    {
        return $this->concepto === self::CONCEPTO_MENSUALIDAD;
    }

    /** Sin pagar todavía y aún cobrable: programado (a tiempo o en reintento). */
    public function estaPendiente(): bool
    {
        return in_array($this->estado, self::ESTADOS_PENDIENTES, true);
    }

    /** La fecha de cobro ya llegó o pasó. */
    public function estaVencido(): bool
    {
        return $this->fecha_programada !== null && ! $this->fecha_programada->gt(Carbon::today());
    }

    public function tieneDescuento(): bool
    {
        return $this->monto_original !== null && $this->monto_original > $this->monto;
    }

    /** Valor de lista del cobro (antes de cualquier descuento). */
    public function valorSinDescuento(): int
    {
        return (int) ($this->monto_original ?: $this->monto);
    }

    /** Pago recibido en sede (no pasó por la tarjeta inscrita). */
    public function esPagoManual(): bool
    {
        return $this->medio_pago !== null && $this->medio_pago !== self::MEDIO_TARJETA;
    }

    public function nombreMedioPago(): ?string
    {
        if ($this->medio_pago === null) {
            return null;
        }

        return $this->medio_pago === self::MEDIO_TARJETA
            ? 'Tarjeta inscrita'
            : (self::MEDIOS_MANUALES[$this->medio_pago] ?? ucfirst($this->medio_pago));
    }
}
