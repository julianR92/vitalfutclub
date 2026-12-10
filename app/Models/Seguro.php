<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cobertura de seguro pagada por una persona. */
class Seguro extends Model
{
    protected $table = 'seguros';

    protected $fillable = [
        'persona_id', 'suscripcion_id', 'suscripcion_cobro_id', 'orden_id',
        'valor', 'vigente_desde', 'vigente_hasta', 'estado',
    ];

    protected $casts = [
        'valor' => 'integer',
        'vigente_desde' => 'date',
        'vigente_hasta' => 'date',
    ];

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    public function scopeVigentes($query, $fecha = null)
    {
        $fecha = $fecha ?: today();

        return $query->where('estado', 'vigente')
            ->whereDate('vigente_desde', '<=', $fecha)
            ->whereDate('vigente_hasta', '>=', $fecha);
    }
}
