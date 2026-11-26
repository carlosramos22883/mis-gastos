<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras en cuotas que se registraron a medio plan (ej. «cuotas 19 a 36 de 36»): cuántas cuotas ya se habían pagado
 * antes, el plazo del banco y el monto original, para saber el total, lo pagado y lo que falta.
 * Pagos de deudas en cuotas: "adelanto" = se aplicó a las últimas cuotas (de la última hacia atrás).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimientos_tarjeta', function (Blueprint $table) {
            $table->unsignedSmallInteger('cuotas_previas')->default(0)->after('dia_cuota');
            $table->unsignedSmallInteger('plazo_original')->nullable()->after('cuotas_previas');
            $table->decimal('monto_original', 15, 2)->nullable()->after('plazo_original');
        });

        Schema::table('deuda_pagos', function (Blueprint $table) {
            $table->boolean('adelanto')->default(false)->after('monto');
        });
    }

    public function down(): void
    {
        Schema::table('deuda_pagos', fn (Blueprint $table) => $table->dropColumn('adelanto'));
        Schema::table('movimientos_tarjeta', fn (Blueprint $table) => $table->dropColumn(['cuotas_previas', 'plazo_original', 'monto_original']));
    }
};
