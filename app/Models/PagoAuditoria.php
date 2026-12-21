<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rastro de auditoría de pagos. Solo se insertan filas; no se editan ni
 * se borran (ver App\Services\Pagos\AuditoriaPagos).
 */
class PagoAuditoria extends Model
{
    protected $table = 'pagos_auditoria';

    const UPDATED_AT = null;

    protected $fillable = [
        'entidad_tipo', 'entidad_id', 'evento', 'estado_anterior', 'estado_nuevo',
        'detalle', 'origen', 'user_id', 'ip',
    ];

    protected $casts = [
        'detalle' => 'array',
        'created_at' => 'datetime',
    ];

    /** Usuario del panel que hizo la acción (NULL en las automáticas). */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
