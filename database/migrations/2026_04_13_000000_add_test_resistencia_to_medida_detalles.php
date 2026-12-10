<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // La columna ya existe en las bases creadas desde vitalfut.sql.
        if (Schema::hasColumn('medida_detalles', 'test_resistencia')) {
            return;
        }

        Schema::table('medida_detalles', function (Blueprint $table) {
            $table->decimal('test_resistencia', 4, 1)->nullable()->after('elasticidad');
        });
    }

    public function down(): void
    {
        // Sin reversa: la columna forma parte del esquema base (vitalfut.sql)
        // y eliminarla borraría datos de medidas ya registrados.
    }
};
