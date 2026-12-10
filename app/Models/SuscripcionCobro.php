<?php

namespace App\Models;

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
    const ESTADO_FALLIDO = 'fallido';       // agotó los intentos
    const ESTADO_CANCELADO = 'cancelado';

    protected $fillable = [
        'suscripcion_id', 'concepto', 'numero_ciclo', 'periodo_desde', 'periodo_hasta',
        'monto', 'fecha_programada', 'estado', 'intentos', 'proximo_intento',
        'ultimo_intento_at', 'per_plan_id', 'transaccion_id', 'aprobado_at', 'mensaje',
    ];

    protected $casts = [
        'numero_ciclo' => 'integer',
        'monto' => 'integer',
        'intentos' => 'integer',
        'periodo_desde' => 'date',
        'periodo_hasta' => 'date',
        'fecha_programada' => 'date',
        'proximo_intento' => 'date',
        'ultimo_intento_at' => 'datetime',
        'aprobado_at' => 'datetime',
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
}
