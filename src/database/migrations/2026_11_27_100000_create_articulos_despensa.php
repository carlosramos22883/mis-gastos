<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Despensa por artículos: lo que se acaba y va a la lista es el artículo («Cereal»); los productos pasan a ser sus
 * opciones aceptadas («Zucaritas 860 g», «Choco Krispis 500 g»), en orden de preferencia y con sus precios.
 * Cada producto que ya existía queda como la única opción de un artículo con su mismo nombre y su estado en casa.
 */
return new class extends Migration
{
    private const DE_ARTICULO = ['categoria_despensa_id', 'importancia', 'duracion', 'cantidad_ideal', 'avisar_cuando', 'en_casa', 'por_acabarse', 'vence_el', 'despensa_actualizada_at'];

    public function up(): void
    {
        Schema::create('articulos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hogar_id')->constrained('hogares')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nombre', 100);
            $table->foreignId('categoria_despensa_id')->constrained('categorias_despensa')->restrictOnDelete();
            $table->string('importancia', 10)->default('basico'); // basico | ocasional
            $table->string('duracion', 12)->default('duradero'); // perecedero | duradero
            $table->unsignedSmallInteger('cantidad_ideal')->nullable(); // cuántos tener en casa
            $table->unsignedSmallInteger('avisar_cuando')->nullable(); // pasa a la lista al quedar esta cantidad
            $table->unsignedSmallInteger('en_casa')->nullable();
            $table->boolean('por_acabarse')->default(false);
            $table->date('vence_el')->nullable();
            $table->timestamp('despensa_actualizada_at')->nullable();
            $table->unsignedTinyInteger('margen')->nullable(); // % que se paga de más por una opción de más arriba
            $table->text('notas')->nullable();
            $table->boolean('activo')->default(true); // archivado: sale de la lista sin perder su historial
            $table->timestamps();
            $table->index(['hogar_id', 'activo']);
        });

        Schema::table('productos', function (Blueprint $table) {
            $table->foreignId('articulo_id')->nullable()->after('user_id')->constrained('articulos')->cascadeOnDelete();
            $table->unsignedSmallInteger('orden')->default(0)->after('articulo_id'); // 0 = la favorita
        });
        Schema::table('lista_compra_items', function (Blueprint $table) {
            $table->foreignId('articulo_id')->nullable()->after('lista_compra_id')->constrained('articulos')->nullOnDelete();
        });

        $ahora = now();
        foreach (DB::table('productos')->orderBy('id')->get() as $p) {
            $articulo = DB::table('articulos')->insertGetId([
                'hogar_id' => $p->hogar_id, 'user_id' => $p->user_id, 'nombre' => $p->nombre, 'categoria_despensa_id' => $p->categoria_despensa_id,
                'importancia' => $p->importancia, 'duracion' => $p->duracion, 'cantidad_ideal' => $p->cantidad_ideal, 'avisar_cuando' => $p->avisar_cuando,
                'en_casa' => $p->en_casa, 'por_acabarse' => $p->por_acabarse, 'vence_el' => $p->vence_el, 'despensa_actualizada_at' => $p->despensa_actualizada_at,
                'notas' => $p->notas, 'activo' => $p->activo, 'created_at' => $p->created_at ?? $ahora, 'updated_at' => $ahora,
            ]);
            DB::table('productos')->where('id', $p->id)->update(['articulo_id' => $articulo, 'notas' => null]);
            DB::table('lista_compra_items')->where('producto_id', $p->id)->update(['articulo_id' => $articulo]);
        }

        Schema::table('lista_compra_items', function (Blueprint $table) {
            $table->dropUnique(['lista_compra_id', 'producto_id']); // el producto ahora es la opción que se llevó
            $table->unique(['lista_compra_id', 'articulo_id']);
        });
        Schema::table('productos', function (Blueprint $table) {
            $table->dropIndex(['hogar_id', 'activo']);
            $table->dropConstrainedForeignId('categoria_despensa_id');
            $table->dropColumn(['importancia', 'duracion', 'acepta_otra_marca', 'cantidad_ideal', 'avisar_cuando', 'en_casa', 'por_acabarse', 'vence_el', 'despensa_actualizada_at', 'activo']);
            $table->string('nombre', 100)->nullable()->change(); // vacío: se llama como su artículo (ej. Papel higiénico Scott)
            $table->index(['articulo_id', 'orden']);
        });
        DB::statement('ALTER TABLE productos ALTER COLUMN articulo_id SET NOT NULL');
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropIndex(['articulo_id', 'orden']);
            $table->foreignId('categoria_despensa_id')->nullable()->constrained('categorias_despensa')->restrictOnDelete();
            $table->string('importancia', 10)->default('basico');
            $table->string('duracion', 12)->default('duradero');
            $table->boolean('acepta_otra_marca')->default(false);
            $table->unsignedSmallInteger('cantidad_ideal')->nullable();
            $table->unsignedSmallInteger('avisar_cuando')->nullable();
            $table->unsignedSmallInteger('en_casa')->nullable();
            $table->boolean('por_acabarse')->default(false);
            $table->date('vence_el')->nullable();
            $table->timestamp('despensa_actualizada_at')->nullable();
            $table->boolean('activo')->default(true);
        });
        foreach (DB::table('articulos')->get() as $a) {
            $campos = collect((array) $a)->only(self::DE_ARTICULO)->all();
            DB::table('productos')->where('articulo_id', $a->id)->update($campos + ['activo' => $a->activo, 'acepta_otra_marca' => DB::table('productos')->where('articulo_id', $a->id)->count() > 1]);
            DB::table('productos')->where('articulo_id', $a->id)->whereNull('nombre')->update(['nombre' => $a->nombre]);
        }
        DB::statement('ALTER TABLE productos ALTER COLUMN categoria_despensa_id SET NOT NULL');
        Schema::table('productos', function (Blueprint $table) {
            $table->string('nombre', 100)->nullable(false)->change();
            $table->index(['hogar_id', 'activo']);
        });
        Schema::table('lista_compra_items', function (Blueprint $table) {
            $table->dropUnique(['lista_compra_id', 'articulo_id']);
            $table->unique(['lista_compra_id', 'producto_id']);
            $table->dropConstrainedForeignId('articulo_id');
        });
        Schema::table('productos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('articulo_id');
            $table->dropColumn('orden');
        });
        Schema::dropIfExists('articulos');
    }
};
