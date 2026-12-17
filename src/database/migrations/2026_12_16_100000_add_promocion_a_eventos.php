<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promoción (descuento) de un evento, ej. las de Uber Eats: se resta de la cuenta. "todos" = un monto repartido entre
 * todos según lo que consumió cada uno; "personas" = el monto que se le descuenta a cada participante (su columna).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventos', function (Blueprint $table) {
            $table->string('promocion_tipo', 12)->default('ninguna')->after('propina_valor'); // ninguna | todos | personas
            $table->decimal('promocion_valor', 15, 2)->default(0)->after('promocion_tipo');
        });
        Schema::table('evento_participantes', function (Blueprint $table) {
            $table->decimal('promocion', 15, 2)->default(0)->after('es_pagador');
        });
    }

    public function down(): void
    {
        Schema::table('evento_participantes', function (Blueprint $table) {
            $table->dropColumn('promocion');
        });
        Schema::table('eventos', function (Blueprint $table) {
            $table->dropColumn(['promocion_tipo', 'promocion_valor']);
        });
    }
};
