<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobros del débito automático gestionados desde el panel:
 *
 *  - descuento sobre un cobro pendiente (se conserva el valor original, el
 *    motivo y quién lo aplicó);
 *  - pago recibido por un medio distinto a la tarjeta inscrita (efectivo,
 *    transferencia, datáfono), con quién lo registró.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('suscripcion_cobros', 'medio_pago')) {
            return;
        }

        Schema::table('suscripcion_cobros', function (Blueprint $table) {
            $table->unsignedInteger('monto_original')->nullable()->after('monto')
                ->comment('Valor antes del descuento aplicado desde el panel. NULL = sin descuento');
            $table->string('descuento_motivo', 255)->nullable()->after('monto_original');
            $table->foreignId('descuento_por')->nullable()->after('descuento_motivo')->constrained('users');
            $table->dateTime('descuento_at')->nullable()->after('descuento_por');

            $table->string('medio_pago', 20)->nullable()->after('aprobado_at')
                ->comment('Cómo se pagó: tarjeta (pasarela), efectivo, transferencia, datafono, otro. NULL = sin pagar');
            $table->string('pago_referencia', 60)->nullable()->after('medio_pago')
                ->comment('Número de recibo o comprobante del pago recibido en sede');
            $table->string('pago_observacion', 255)->nullable()->after('pago_referencia');
            $table->foreignId('pago_registrado_por')->nullable()->after('pago_observacion')->constrained('users');
        });

        // Todo lo cobrado hasta hoy se pagó con la tarjeta inscrita.
        DB::table('suscripcion_cobros')->where('estado', 'aprobado')->update(['medio_pago' => 'tarjeta']);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('suscripcion_cobros', 'medio_pago')) {
            return;
        }

        Schema::table('suscripcion_cobros', function (Blueprint $table) {
            $table->dropForeign(['descuento_por']);
            $table->dropForeign(['pago_registrado_por']);
            $table->dropColumn([
                'monto_original', 'descuento_motivo', 'descuento_por', 'descuento_at',
                'medio_pago', 'pago_referencia', 'pago_observacion', 'pago_registrado_por',
            ]);
        });
    }
};
