<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Casts\Attribute;

class Plan extends Model
{
    use HasFactory;

    protected $table="planes";

    const TIPO_SUSCRIPCION = 'suscripcion'; // débito automático (cobro mensual con token)
    const TIPO_PREPAGO = 'prepago';         // pago único

    const SEGURO_NO_APLICA = 'no_aplica';
    const SEGURO_OPCIONAL = 'opcional';
    const SEGURO_OBLIGATORIO = 'obligatorio';

      protected $fillable = [
        'nombre_plan',
        'numero_clases',
        'numero_dias',
        'valor',
        'sede_id',
        'ciudad_id',
        'descripcion_corta',
        'visible_web',
        'orden',
        'descuento',
        'tipo_plan',
        'status',
        'duracion_meses',
        'permanencia_meses',
        'preaviso_cancelacion_dias',
        'multa_cancelacion_valor',
        'seguro_modo',
        'seguro_valor',
        'seguro_dias_cobro',
        'seguro_vigencia_meses',
        'acceso_todas_sedes',
    ];

     protected $casts = [
        'numero_clases' => 'integer',
        'numero_dias' => 'integer',
        'valor' => 'integer',
        'visible_web' => 'boolean',
        'orden' => 'integer',
        'descuento' => 'decimal:2',
        'status' => 'integer',
        'duracion_meses' => 'integer',
        'permanencia_meses' => 'integer',
        'preaviso_cancelacion_dias' => 'integer',
        'multa_cancelacion_valor' => 'integer',
        'seguro_valor' => 'integer',
        'seguro_dias_cobro' => 'integer',
        'seguro_vigencia_meses' => 'integer',
        'acceso_todas_sedes' => 'boolean',
    ];

    protected $appends = [
        'precio_final',
        'tiene_descuento',
        'ahorro',
    ];

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    public function perPlanes(): HasMany
    {
        return $this->hasMany(PerPlanes::class);
    }


    /**
     * Relación: Un plan pertenece a una ciudad
     */
    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_id');
    }

    /**
     * Relación: Un plan tiene muchos detalles
     */
    public function detalles(): HasMany
    {
        return $this->hasMany(PlanDetalle::class, 'plan_id')->orderBy('orden');
    }

    /**
     * Relación: tramos de tarifa por mes (débito automático)
     */
    public function tarifas(): HasMany
    {
        return $this->hasMany(PlanTarifa::class, 'plan_id')->orderBy('mes_desde');
    }

    public function esSuscripcion(): bool
    {
        return $this->tipo_plan === self::TIPO_SUSCRIPCION;
    }

    public function esPrepago(): bool
    {
        return $this->tipo_plan === self::TIPO_PREPAGO;
    }

    /**
     * Tramos de tarifa como arreglos planos (para copiarlos a la suscripción).
     */
    public function tarifasNormalizadas(): array
    {
        return \App\Services\Pagos\TarifaCalculator::normalizar($this->tarifas);
    }

    /**
     * Valor de la mensualidad del mes indicado (1 = primer mes). Sin tramos
     * de tarifa se cobra precio_final todos los meses.
     */
    public function valorMes(int $mes): int
    {
        return \App\Services\Pagos\TarifaCalculator::valorParaMes(
            $this->tarifasNormalizadas(),
            $mes,
            (int) round($this->precio_final)
        );
    }

    /**
     * Valor mensual una vez termina la promoción de los primeros meses.
     */
    public function valorRecurrente(): int
    {
        return \App\Services\Pagos\TarifaCalculator::valorRecurrente(
            $this->tarifasNormalizadas(),
            (int) round($this->precio_final)
        );
    }

    public function tieneSeguro(): bool
    {
        return $this->seguro_modo !== self::SEGURO_NO_APLICA && $this->seguro_valor > 0;
    }

    /**
     * Scope: planes activos
     */
    public function scopeActivos($query)
    {
        return $query->where('status', 1);
    }

      /**
     * Accessor: Precio final con descuento aplicado
     */
    public function getPrecioFinalAttribute()
    {
        if ($this->descuento > 0) {
            $descuentoAplicado = $this->valor * ($this->descuento / 100);
            return $this->valor - $descuentoAplicado;
        }
        return $this->valor;
    }

    /**
     * Accessor: Verifica si tiene descuento activo
     */
    public function getTieneDescuentoAttribute()
    {
        return $this->descuento > 0;
    }

    /**
     * Accessor: Monto ahorrado por descuento
     */
    public function getAhorroAttribute()
    {
        if ($this->descuento > 0) {
            return $this->valor * ($this->descuento / 100);
        }
        return 0;
    }

    /**
     * Scope: Planes visibles en web
     */
    public function scopeVisiblesWeb($query)
    {
        return $query->where('visible_web', 1)->orderBy('orden');
    }

    /**
     * Scope: Planes por ciudad
     */
    public function scopePorCiudad($query, int $ciudadId)
    {
        return $query->where('ciudad_id', $ciudadId);
    }

    /**
     * Get the route key name for Laravel route model binding.
     */
    public function getRouteKeyName()
    {
        return 'id';
    }

}
