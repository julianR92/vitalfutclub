<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Condiciones comerciales de los planes para pagos en línea:
 * duración / permanencia / cancelación, seguro y tarifas por mes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planes', function (Blueprint $table) {
            $table->unsignedSmallInteger('duracion_meses')->nullable()
                ->comment('Débito automático: total de meses a cobrar. NULL = indefinido hasta cancelar');
            $table->unsignedSmallInteger('permanencia_meses')->default(0)
                ->comment('Fidelidad mínima en meses (0 = sin permanencia)');
            $table->unsignedSmallInteger('preaviso_cancelacion_dias')->default(30)
                ->comment('Días de preaviso para cancelar el débito automático');
            $table->unsignedInteger('multa_cancelacion_valor')->default(0)
                ->comment('Multa en COP por cancelar sin cumplir permanencia o preaviso');
            $table->enum('seguro_modo', ['no_aplica', 'opcional', 'obligatorio'])->default('no_aplica')
                ->comment('Si el plan cobra seguro: no aplica, lo elige el cliente o es obligatorio');
            $table->unsignedInteger('seguro_valor')->default(59000)
                ->comment('Valor del seguro en COP');
            $table->unsignedSmallInteger('seguro_dias_cobro')->default(15)
                ->comment('Días después del primer pago en que se cobra el seguro');
            $table->unsignedSmallInteger('seguro_vigencia_meses')->default(12)
                ->comment('Meses de cobertura de cada cobro de seguro');
            $table->boolean('acceso_todas_sedes')->default(false)
                ->comment('1 = el plan permite entrenar en cualquier sede');
        });

        // "suscripcion" deja de significar 365 días fijos: ahora es el débito automático.
        DB::statement("ALTER TABLE `planes` MODIFY `tipo_plan` enum('suscripcion','prepago') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'prepago' COMMENT 'Tipo: suscripcion (débito automático mensual) o prepago (pago único)'");

        Schema::create('plan_tarifas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('planes')->onDelete('cascade');
            $table->unsignedSmallInteger('mes_desde')->comment('Primer mes (ciclo) al que aplica, desde 1');
            $table->unsignedSmallInteger('mes_hasta')->nullable()->comment('Último mes al que aplica. NULL = en adelante');
            $table->unsignedInteger('valor')->comment('Valor a cobrar en COP en cada mes del rango');
            $table->timestamps();

            $table->unique(['plan_id', 'mes_desde'], 'uq_plan_tarifas_plan_mes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_tarifas');

        Schema::table('planes', function (Blueprint $table) {
            $table->dropColumn([
                'duracion_meses',
                'permanencia_meses',
                'preaviso_cancelacion_dias',
                'multa_cancelacion_valor',
                'seguro_modo',
                'seguro_valor',
                'seguro_dias_cobro',
                'seguro_vigencia_meses',
                'acceso_todas_sedes',
            ]);
        });
    }
};
