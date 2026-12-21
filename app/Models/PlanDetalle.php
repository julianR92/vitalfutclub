<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanDetalle extends Model
{
    use HasFactory;

    protected $table = 'planes_detalles';

    /**
     * Tipos de detalle y cómo los pinta la landing en la tarjeta del plan
     * (planes-by-city.component):
     *  - caracteristica: lo que incluye el plan; icono naranja, texto normal.
     *  - beneficio: ventaja que se quiere resaltar; icono verde, texto en negrita.
     *  - restriccion: condición o límite; en gris y al final de la lista.
     */
    const TIPOS = [
        'caracteristica' => 'Característica',
        'beneficio' => 'Beneficio',
        'restriccion' => 'Restricción',
    ];

    /** Clase de Font Awesome 5 (la landing la usa tal cual), p. ej. "fas fa-futbol". */
    const ICONO_VALIDO = '/^fa[srlbd]? fa-[a-z0-9\-]+$/';

    protected $fillable = [
        'plan_id',
        'titulo',
        'descripcion',
        'icono',
        'orden',
        'tipo',
    ];

    protected $casts = [
        'orden' => 'integer',
    ];

    /**
     * Relación: Un detalle pertenece a un plan
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /**
     * Scope: Ordenar por campo orden
     */
    public function scopeOrdenado($query)
    {
        return $query->orderBy('orden');
    }

    /**
     * Scope: Filtrar por tipo
     */
    public function scopePorTipo($query, string $tipo)
    {
        return $query->where('tipo', $tipo);
    }

    /**
     * Get the route key name for Laravel route model binding.
     */
    public function getRouteKeyName()
    {
        return 'id';
    }
}
