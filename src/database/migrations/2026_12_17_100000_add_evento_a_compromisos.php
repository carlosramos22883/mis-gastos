<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compromiso de un evento que pagó alguien de fuera del hogar: lo que les toca a los miembros del hogar (su parte a
 * quien pagó). Lo crea y lo mantiene al día el evento (EventoService); se borra con el evento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compromisos', function (Blueprint $table) {
            $table->foreignId('evento_id')->nullable()->after('contacto_id')->constrained('eventos')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('compromisos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('evento_id');
        });
    }
};
