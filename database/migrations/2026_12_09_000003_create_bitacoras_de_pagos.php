<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora cruda de notificaciones de la pasarela y auditoría de pagos.
 * Ambas tablas son de solo inserción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhooks_pasarela', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pasarela_id')->nullable()->constrained('pasarelas_pago');
            $table->unsignedBigInteger('request_id')->nullable()->index();
            $table->string('referencia', 100)->nullable();
            $table->string('estado_notificado', 30)->nullable();
            $table->json('payload')->nullable();
            $table->boolean('firma_valida')->default(false);
            $table->boolean('procesado')->default(false);
            $table->dateTime('procesado_at')->nullable();
            $table->string('resultado', 255)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });

        Schema::create('pagos_auditoria', function (Blueprint $table) {
            $table->id();
            $table->string('entidad_tipo', 40)->comment('orden, suscripcion, cobro, token, transaccion, seguro');
            $table->unsignedBigInteger('entidad_id');
            $table->string('evento', 60);
            $table->string('estado_anterior', 40)->nullable();
            $table->string('estado_nuevo', 40)->nullable();
            $table->json('detalle')->nullable();
            $table->enum('origen', ['web', 'webhook', 'cron', 'admin', 'sistema'])->default('sistema');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['entidad_tipo', 'entidad_id'], 'idx_auditoria_entidad');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_auditoria');
        Schema::dropIfExists('webhooks_pasarela');
    }
};
