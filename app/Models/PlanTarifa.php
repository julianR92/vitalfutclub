<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Valor a cobrar por un plan en un rango de meses (ciclos).
 * Ej.: meses 1-2 = 75.000; mes 3 en adelante = 119.900.
 */
class PlanTarifa extends Model
{
    protected $table = 'plan_tarifas';

    protected $fillable = [
        'plan_id',
        'mes_desde',
        'mes_hasta',
        'valor',
    ];

    protected $casts = [
        'mes_desde' => 'integer',
        'mes_hasta' => 'integer',
        'valor' => 'integer',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }
}
