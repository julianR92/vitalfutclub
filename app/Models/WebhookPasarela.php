<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bitácora cruda de cada notificación recibida de la pasarela. */
class WebhookPasarela extends Model
{
    protected $table = 'webhooks_pasarela';

    protected $fillable = [
        'pasarela_id', 'request_id', 'referencia', 'estado_notificado', 'payload',
        'firma_valida', 'procesado', 'procesado_at', 'resultado', 'ip',
    ];

    protected $casts = [
        'payload' => 'array',
        'firma_valida' => 'boolean',
        'procesado' => 'boolean',
        'procesado_at' => 'datetime',
    ];
}
