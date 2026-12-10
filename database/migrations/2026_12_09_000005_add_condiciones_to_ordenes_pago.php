<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La orden guarda las condiciones del plan con las que el cliente compró
 * (precios por mes, duración, permanencia, cancelación y seguro). Si el plan
 * se edita mientras la orden está abierta, el débito se activa con lo que el
 * cliente vio al pagar, no con lo que el plan diga después.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ordenes_pago', 'condiciones')) {
            return;
        }

        Schema::table('ordenes_pago', function (Blueprint $table) {
            $table->json('condiciones')->nullable()->after('moneda')
                ->comment('Condiciones del plan al crear la orden (tarifas, duración, permanencia, cancelación, seguro)');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ordenes_pago', 'condiciones')) {
            return;
        }

        Schema::table('ordenes_pago', function (Blueprint $table) {
            $table->dropColumn('condiciones');
        });
    }
};
