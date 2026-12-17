<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cargos de un evento (ej. envío y tasa de servicio de Uber Eats): un monto que se divide en partes iguales entre todos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventos', function (Blueprint $table) {
            $table->decimal('cargos_valor', 15, 2)->default(0)->after('propina_valor');
        });
    }

    public function down(): void
    {
        Schema::table('eventos', function (Blueprint $table) {
            $table->dropColumn('cargos_valor');
        });
    }
};
