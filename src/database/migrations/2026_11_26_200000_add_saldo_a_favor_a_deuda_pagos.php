<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saldo a favor de un contacto: lo que pagó de más y decidió que quede para lo próximo que deba. Es un pago sin deuda
 * (deuda_id nulo) con su contacto; al anotarle una deuda nueva, se le aplica solo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deuda_pagos', function (Blueprint $table) {
            $table->foreignId('contacto_id')->nullable()->after('deuda_id')->constrained('contactos')->cascadeOnDelete();
            $table->foreignId('deuda_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('deuda_pagos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contacto_id');
        });
    }
};
