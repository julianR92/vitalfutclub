<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Órdenes de pago web, tokens de tarjeta, suscripciones (débito automático),
 * cobros programados y coberturas de seguro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tokens_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pasarela_id')->constrained('pasarelas_pago');
            $table->foreignId('persona_id')->nullable()->constrained('personas')
                ->comment('NULL mientras la persona aún no se ha creado (cliente nuevo)');
            $table->text('token')->comment('Token de la pasarela, cifrado con APP_KEY');
            $table->text('subtoken')->nullable()->comment('Subtoken de la pasarela, cifrado con APP_KEY');
            $table->char('token_hash', 64)->index()->comment('SHA-256 del token para búsquedas sin descifrar');
            $table->string('franquicia', 30)->nullable();
            $table->string('franquicia_nombre', 60)->nullable();
            $table->string('banco', 120)->nullable();
            $table->string('ultimos_digitos', 4)->nullable();
            $table->date('valido_hasta')->nullable();
            $table->enum('estado', ['activo', 'invalidado', 'vencido'])->default('activo')->index();
            $table->dateTime('invalidado_at')->nullable();
            $table->string('motivo_invalidacion', 150)->nullable();
            $table->timestamps();
        });

        Schema::create('ordenes_pago', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique()->comment('Identificador público de la orden (página de resultado)');
            $table->string('referencia', 32)->nullable()->unique()->comment('Referencia enviada a la pasarela');
            $table->foreignId('pasarela_id')->constrained('pasarelas_pago');
            $table->foreignId('plan_id')->constrained('planes');
            $table->foreignId('sede_id')->nullable()->constrained('sedes');
            $table->foreignId('persona_id')->nullable()->constrained('personas')
                ->comment('NULL si el cliente es nuevo: se crea al aprobarse el pago');
            $table->enum('tipo', ['pago_unico', 'suscripcion']);
            $table->string('tipo_doc', 30)->nullable();
            $table->string('documento', 20)->index();
            $table->text('datos_cliente')->nullable()->comment('Datos del cliente nuevo (JSON cifrado con APP_KEY)');
            $table->boolean('cliente_existia')->default(false);
            $table->date('fecha_inicio')->nullable()->comment('Solo pago único; el débito inicia el día del pago');
            $table->unsignedInteger('monto_plan')->comment('Valor del plan cobrado en el pago inicial');
            $table->unsignedInteger('monto_seguro')->default(0)->comment('Seguro incluido en el pago inicial');
            $table->unsignedInteger('monto_total');
            $table->boolean('incluye_seguro')->default(false);
            $table->char('moneda', 3)->default('COP');
            $table->enum('estado', ['creada', 'pendiente', 'procesando', 'aprobada', 'rechazada', 'expirada', 'error'])
                ->default('creada')->index();
            $table->unsignedBigInteger('request_id')->nullable()->index()->comment('requestId de la sesión en la pasarela');
            $table->string('process_url', 500)->nullable();
            $table->string('estado_pasarela', 30)->nullable();
            $table->string('mensaje', 255)->nullable();
            $table->dateTime('expira_en')->nullable();
            $table->string('idempotency_key', 80)->nullable()->unique();
            $table->dateTime('acepta_terminos_at')->nullable();
            $table->dateTime('acepta_datos_at')->nullable();
            $table->dateTime('acepta_debito_at')->nullable();
            $table->string('version_textos', 20)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->foreignId('token_id')->nullable()->constrained('tokens_pago');
            $table->foreignId('per_plan_id')->nullable()->constrained('per_planes');
            $table->unsignedBigInteger('suscripcion_id')->nullable()->index();
            $table->dateTime('ultima_consulta_at')->nullable();
            $table->dateTime('resuelta_at')->nullable();
            $table->timestamps();

            $table->index(['estado', 'expira_en'], 'idx_ordenes_estado_expira');
        });

        Schema::create('suscripciones', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('persona_id')->constrained('personas');
            $table->foreignId('plan_id')->constrained('planes');
            $table->foreignId('sede_id')->nullable()->constrained('sedes');
            $table->foreignId('orden_id')->nullable()->constrained('ordenes_pago');
            $table->foreignId('token_id')->nullable()->constrained('tokens_pago');
            $table->enum('estado', ['activa', 'en_mora', 'cancelacion_programada', 'cancelada', 'finalizada'])
                ->default('activa')->index();
            $table->date('fecha_inicio');
            $table->unsignedTinyInteger('dia_cobro')->comment('Día del mes en que se cobra (aniversario del inicio)');
            $table->date('proximo_cobro')->nullable()->index()->comment('Fecha de la próxima mensualidad');
            $table->unsignedSmallInteger('ciclo_actual')->default(0)->comment('Mensualidades pagadas');
            $table->unsignedSmallInteger('duracion_meses')->nullable()->comment('Copia del plan al contratar. NULL = indefinido');
            $table->date('permanencia_hasta')->nullable();
            $table->unsignedSmallInteger('preaviso_cancelacion_dias')->default(30);
            $table->unsignedInteger('multa_cancelacion_valor')->default(0);
            $table->json('tarifas')->comment('Copia de plan_tarifas al contratar');
            $table->boolean('seguro_incluido')->default(false);
            $table->unsignedInteger('seguro_valor')->default(0);
            $table->unsignedSmallInteger('seguro_dias_cobro')->default(15);
            $table->unsignedSmallInteger('seguro_vigencia_meses')->default(12);
            $table->date('fecha_fin')->nullable()->comment('Fecha en que terminó o terminará el servicio');
            $table->dateTime('cancelacion_solicitada_at')->nullable();
            $table->date('cancelacion_efectiva')->nullable();
            $table->unsignedInteger('cancelacion_multa')->default(0);
            $table->string('motivo_baja', 30)->nullable()->comment('mora, cliente, admin, fin_plan');
            $table->string('observacion', 255)->nullable();
            $table->foreignId('cancelada_por')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['persona_id', 'estado'], 'idx_suscripciones_persona_estado');
        });

        Schema::create('suscripcion_cobros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('suscripcion_id')->constrained('suscripciones');
            $table->enum('concepto', ['mensualidad', 'seguro', 'multa']);
            $table->unsignedSmallInteger('numero_ciclo')->comment('Mes del plan (mensualidad) o consecutivo del concepto');
            $table->date('periodo_desde')->nullable();
            $table->date('periodo_hasta')->nullable();
            $table->unsignedInteger('monto');
            $table->date('fecha_programada')->index();
            $table->enum('estado', ['programado', 'en_proceso', 'aprobado', 'fallido', 'cancelado'])
                ->default('programado')->index();
            $table->unsignedTinyInteger('intentos')->default(0);
            $table->date('proximo_intento')->nullable()->index();
            $table->dateTime('ultimo_intento_at')->nullable();
            $table->foreignId('per_plan_id')->nullable()->constrained('per_planes');
            $table->unsignedBigInteger('transaccion_id')->nullable()->comment('Transacción aprobada');
            $table->dateTime('aprobado_at')->nullable();
            $table->string('mensaje', 255)->nullable();
            $table->timestamps();

            $table->unique(['suscripcion_id', 'concepto', 'numero_ciclo'], 'uq_cobro_suscripcion_concepto_ciclo');
        });

        Schema::create('seguros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('persona_id')->constrained('personas');
            $table->foreignId('suscripcion_id')->nullable()->constrained('suscripciones');
            $table->foreignId('suscripcion_cobro_id')->nullable()->constrained('suscripcion_cobros');
            $table->foreignId('orden_id')->nullable()->constrained('ordenes_pago');
            $table->unsignedInteger('valor');
            $table->date('vigente_desde');
            $table->date('vigente_hasta');
            $table->enum('estado', ['vigente', 'anulado'])->default('vigente');
            $table->timestamps();

            $table->index(['persona_id', 'vigente_hasta'], 'idx_seguros_persona_vigencia');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seguros');
        Schema::dropIfExists('suscripcion_cobros');
        Schema::dropIfExists('suscripciones');
        Schema::dropIfExists('ordenes_pago');
        Schema::dropIfExists('tokens_pago');
    }
};
