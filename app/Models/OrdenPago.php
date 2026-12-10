<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Intento de compra iniciado desde la web. Es la fuente de verdad del pago:
 * todo valor se calcula en el servidor al crearla.
 */
class OrdenPago extends Model
{
    protected $table = 'ordenes_pago';

    const TIPO_PAGO_UNICO = 'pago_unico';
    const TIPO_SUSCRIPCION = 'suscripcion';

    const ESTADO_CREADA = 'creada';         // aún sin sesión en la pasarela
    const ESTADO_PENDIENTE = 'pendiente';   // el pagador está en la pasarela
    const ESTADO_PROCESANDO = 'procesando'; // la pasarela aún no da un estado final
    const ESTADO_APROBADA = 'aprobada';
    const ESTADO_RECHAZADA = 'rechazada';
    const ESTADO_EXPIRADA = 'expirada';
    const ESTADO_ERROR = 'error';

    /** Estados en los que la orden sigue "viva" y bloquea una compra nueva. */
    const ESTADOS_ABIERTOS = [self::ESTADO_CREADA, self::ESTADO_PENDIENTE, self::ESTADO_PROCESANDO];

    const ESTADOS_FINALES = [self::ESTADO_APROBADA, self::ESTADO_RECHAZADA, self::ESTADO_EXPIRADA, self::ESTADO_ERROR];

    protected $fillable = [
        'uuid', 'referencia', 'pasarela_id', 'plan_id', 'sede_id', 'persona_id', 'tipo',
        'tipo_doc', 'documento', 'datos_cliente', 'cliente_existia', 'fecha_inicio',
        'monto_plan', 'monto_seguro', 'monto_total', 'incluye_seguro', 'moneda', 'condiciones', 'estado',
        'request_id', 'process_url', 'estado_pasarela', 'mensaje', 'expira_en', 'idempotency_key',
        'acepta_terminos_at', 'acepta_datos_at', 'acepta_debito_at', 'version_textos',
        'ip', 'user_agent', 'token_id', 'per_plan_id', 'suscripcion_id',
        'ultima_consulta_at', 'resuelta_at',
    ];

    protected $casts = [
        'datos_cliente' => 'encrypted:array',
        'condiciones' => 'array',
        'cliente_existia' => 'boolean',
        'incluye_seguro' => 'boolean',
        'fecha_inicio' => 'date',
        'monto_plan' => 'integer',
        'monto_seguro' => 'integer',
        'monto_total' => 'integer',
        'request_id' => 'integer',
        'expira_en' => 'datetime',
        'acepta_terminos_at' => 'datetime',
        'acepta_datos_at' => 'datetime',
        'acepta_debito_at' => 'datetime',
        'ultima_consulta_at' => 'datetime',
        'resuelta_at' => 'datetime',
    ];

    protected $hidden = [
        'datos_cliente',
        'idempotency_key',
        'ip',
        'user_agent',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(TokenPago::class, 'token_id');
    }

    public function perPlan(): BelongsTo
    {
        return $this->belongsTo(PerPLanes::class, 'per_plan_id');
    }

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class, 'suscripcion_id');
    }

    public function transacciones(): HasMany
    {
        return $this->hasMany(TransaccionPago::class, 'orden_id');
    }

    public function scopeAbiertas($query)
    {
        return $query->whereIn('estado', self::ESTADOS_ABIERTOS);
    }

    /**
     * Condición del plan con la que se creó la orden. Si la orden es anterior
     * a esta columna (o no trae la clave) se usa el valor actual del plan.
     */
    public function condicion(string $clave, $porDefecto = null)
    {
        $condiciones = (array) $this->condiciones;

        return array_key_exists($clave, $condiciones) ? $condiciones[$clave] : $porDefecto;
    }

    public function esSuscripcion(): bool
    {
        return $this->tipo === self::TIPO_SUSCRIPCION;
    }

    public function estaAbierta(): bool
    {
        return in_array($this->estado, self::ESTADOS_ABIERTOS, true);
    }

    public function esFinal(): bool
    {
        return in_array($this->estado, self::ESTADOS_FINALES, true);
    }
}
