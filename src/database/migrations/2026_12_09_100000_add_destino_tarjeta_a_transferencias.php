<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abono a una tarjeta: una transferencia con destino "tarjeta" (desde efectivo o una cuenta) para subir su disponible
 * aunque no haya estado de cuenta pendiente. En la tarjeta queda como un crédito que baja el próximo corte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transferencias', function (Blueprint $table) {
            $table->foreignId('destino_tarjeta_id')->nullable()->after('destino_cuenta_id')->constrained('tarjetas_credito')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transferencias', function (Blueprint $table) {
            $table->dropConstrainedForeignId('destino_tarjeta_id');
        });
    }
};
