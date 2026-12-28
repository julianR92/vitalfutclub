<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Medio de pago tokenizado por la pasarela. El token se guarda cifrado y
 * nunca se serializa ni se escribe en logs.
 */
class TokenPago extends Model
{
    protected $table = 'tokens_pago';

    const ESTADO_ACTIVO = 'activo';
    const ESTADO_INVALIDADO = 'invalidado';
    const ESTADO_VENCIDO = 'vencido';

    protected $fillable = [
        'pasarela_id', 'persona_id', 'token', 'subtoken', 'token_hash',
        'franquicia', 'franquicia_nombre', 'banco', 'ultimos_digitos', 'valido_hasta',
        'estado', 'invalidado_at', 'motivo_invalidacion',
    ];

    protected $casts = [
        'token' => 'encrypted',
        'subtoken' => 'encrypted',
        'valido_hasta' => 'date',
        'invalidado_at' => 'datetime',
    ];

    protected $hidden = [
        'token',
        'subtoken',
        'token_hash',
    ];

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    public function estaActivo(): bool
    {
        return $this->estado === self::ESTADO_ACTIVO;
    }

    /** Texto para mostrar al cliente o al admin: "Visa terminada en 1111". */
    public function getDescripcionAttribute(): string
    {
        $franquicia = \App\Services\Pagos\Franquicias::nombre($this->franquicia, $this->franquicia_nombre) ?: 'Tarjeta';

        return $this->ultimos_digitos
            ? "{$franquicia} terminada en {$this->ultimos_digitos}"
            : $franquicia;
    }
}
