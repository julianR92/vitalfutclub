<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Débito automático: contrato de cobro mensual con tarjeta tokenizada.
 * Cada mensualidad aprobada genera un per_plan (un periodo de servicio).
 */
class Suscripcion extends Model
{
    protected $table = 'suscripciones';

    const ESTADO_ACTIVA = 'activa';
    const ESTADO_EN_MORA = 'en_mora';                               // mensualidad rechazada en reintento: plan suspendido
    const ESTADO_CANCELACION_PROGRAMADA = 'cancelacion_programada'; // sin más cobros, servicio hasta fecha_fin
    const ESTADO_CANCELADA = 'cancelada';
    const ESTADO_FINALIZADA = 'finalizada';                         // se cobró el último mes del plan

    /** Estados en los que la persona tiene (o tendrá hasta fecha_fin) servicio. */
    const ESTADOS_VIGENTES = [self::ESTADO_ACTIVA, self::ESTADO_EN_MORA, self::ESTADO_CANCELACION_PROGRAMADA];

    /** Estados en los que se siguen programando mensualidades. */
    const ESTADOS_COBRABLES = [self::ESTADO_ACTIVA, self::ESTADO_EN_MORA];

    const BAJA_MORA = 'mora';                 // se agotaron los intentos de cobro
    const BAJA_TARJETA = 'tarjeta_invalida';  // rechazo no recuperable (tarjeta vencida, bloqueada, reportada...)
    const BAJA_CLIENTE = 'cliente';
    const BAJA_ADMIN = 'admin';
    const BAJA_FIN_PLAN = 'fin_plan';

    /** Texto de cada motivo de baja para el panel. */
    const MOTIVOS_BAJA = [
        self::BAJA_MORA => 'Se agotaron los intentos de cobro',
        self::BAJA_TARJETA => 'La tarjeta inscrita ya no se puede cobrar',
        self::BAJA_CLIENTE => 'Solicitud del cliente',
        self::BAJA_ADMIN => 'Administración',
        self::BAJA_FIN_PLAN => 'Terminó el plan',
    ];

    protected $fillable = [
        'uuid', 'persona_id', 'plan_id', 'sede_id', 'orden_id', 'token_id', 'estado',
        'fecha_inicio', 'dia_cobro', 'proximo_cobro', 'ciclo_actual', 'duracion_meses', 'permanencia_hasta',
        'preaviso_cancelacion_dias', 'multa_cancelacion_valor', 'tarifas',
        'seguro_incluido', 'seguro_valor', 'seguro_dias_cobro', 'seguro_vigencia_meses',
        'fecha_fin', 'cancelacion_solicitada_at', 'cancelacion_efectiva', 'cancelacion_multa',
        'motivo_baja', 'observacion', 'cancelada_por',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'proximo_cobro' => 'date',
        'permanencia_hasta' => 'date',
        'fecha_fin' => 'date',
        'cancelacion_efectiva' => 'date',
        'cancelacion_solicitada_at' => 'datetime',
        'ciclo_actual' => 'integer',
        'dia_cobro' => 'integer',
        'duracion_meses' => 'integer',
        'preaviso_cancelacion_dias' => 'integer',
        'multa_cancelacion_valor' => 'integer',
        'cancelacion_multa' => 'integer',
        'tarifas' => 'array',
        'seguro_incluido' => 'boolean',
        'seguro_valor' => 'integer',
        'seguro_dias_cobro' => 'integer',
        'seguro_vigencia_meses' => 'integer',
    ];

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenPago::class, 'orden_id');
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(TokenPago::class, 'token_id');
    }

    public function cobros(): HasMany
    {
        return $this->hasMany(SuscripcionCobro::class, 'suscripcion_id');
    }

    public function perPlanes(): HasMany
    {
        return $this->hasMany(PerPLanes::class, 'suscripcion_id');
    }

    public function transacciones(): HasMany
    {
        return $this->hasMany(TransaccionPago::class, 'suscripcion_id');
    }

    public function scopeVigentes($query)
    {
        return $query->whereIn('estado', self::ESTADOS_VIGENTES);
    }

    /**
     * true si la persona con ese documento tiene el plan suspendido por una
     * mensualidad sin pagar (para explicarlo en el registro de ingreso).
     */
    public static function enMoraPorDocumento(string $documento): bool
    {
        return static::where('estado', self::ESTADO_EN_MORA)
            ->whereHas('persona', function ($q) use ($documento) {
                $q->where('documento', $documento);
            })
            ->exists();
    }

    public function nombreMotivoBaja(): ?string
    {
        if ($this->motivo_baja === null || $this->motivo_baja === '') {
            return null;
        }

        return self::MOTIVOS_BAJA[$this->motivo_baja] ?? $this->motivo_baja;
    }

    public function esVigente(): bool
    {
        return in_array($this->estado, self::ESTADOS_VIGENTES, true);
    }

    public function esCobrable(): bool
    {
        return in_array($this->estado, self::ESTADOS_COBRABLES, true);
    }

    /** true si ya se cobró el último mes pactado (planes con duración fija). */
    public function completoDuracion(): bool
    {
        return $this->duracion_meses !== null && $this->ciclo_actual >= $this->duracion_meses;
    }
}
