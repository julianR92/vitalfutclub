<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * transacciones_pago pasa a registrar cada operación con la pasarela
 * (sesión, cobro con token, invalidación, reverso) y per_planes se enlaza
 * con la orden / suscripción que lo originó.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Sin doctrine/dbal: los cambios de tipo se hacen con SQL directo.
        DB::statement("ALTER TABLE `transacciones_pago` MODIFY `persona_id` BIGINT UNSIGNED NULL COMMENT 'Persona que paga (NULL si aún no existe)'");
        DB::statement("ALTER TABLE `transacciones_pago` MODIFY `estado` ENUM('pendiente','aprobado','rechazado','cancelado','reembolsado','error') NOT NULL DEFAULT 'pendiente'");

        Schema::table('transacciones_pago', function (Blueprint $table) {
            $table->unsignedBigInteger('orden_id')->nullable()->index();
            $table->unsignedBigInteger('suscripcion_id')->nullable()->index();
            $table->unsignedBigInteger('suscripcion_cobro_id')->nullable()->index();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('operacion', 20)->default('sesion_pago')
                ->comment('sesion_pago, sesion_token, collect, invalidate, reverse');
            $table->unsignedBigInteger('request_id')->nullable()->index()->comment('requestId de la pasarela');
            $table->unsignedBigInteger('internal_reference')->nullable()->comment('internalReference de la transacción');
            $table->unsignedTinyInteger('intento')->default(1);
            $table->string('autorizacion', 30)->nullable();
            $table->string('franquicia', 30)->nullable();
            $table->string('banco', 120)->nullable();
            $table->string('ultimos_digitos', 4)->nullable();
            $table->string('estado_pasarela', 30)->nullable();
            $table->string('razon', 20)->nullable();
            $table->string('mensaje', 255)->nullable();
        });

        Schema::table('per_planes', function (Blueprint $table) {
            $table->unsignedBigInteger('suscripcion_id')->nullable()->index()
                ->comment('Suscripción (débito automático) a la que pertenece este periodo');
            $table->unsignedBigInteger('orden_id')->nullable()->index()
                ->comment('Orden de pago web que originó el plan');
            $table->string('origen', 10)->default('panel')->comment('panel o web');
        });

        $existe = DB::table('pasarelas_pago')->where('codigo', 'placetopay')->exists();
        if (! $existe) {
            DB::table('pasarelas_pago')->insert([
                'nombre' => 'PlacetoPay',
                'codigo' => 'placetopay',
                'activo' => 1,
                // Las credenciales viven en .env (config/placetopay.php), no aquí.
                'configuracion' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('per_planes', function (Blueprint $table) {
            $table->dropColumn(['suscripcion_id', 'orden_id', 'origen']);
        });

        Schema::table('transacciones_pago', function (Blueprint $table) {
            $table->dropColumn([
                'orden_id', 'suscripcion_id', 'suscripcion_cobro_id', 'token_id', 'operacion',
                'request_id', 'internal_reference', 'intento', 'autorizacion', 'franquicia',
                'banco', 'ultimos_digitos', 'estado_pasarela', 'razon', 'mensaje',
            ]);
        });
    }
};
