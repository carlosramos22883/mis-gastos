<?php

namespace App\Models;

use App\Models\Catalogos\CategoriaDespensa;
use App\Models\Concerns\PerteneceAHogar;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lo que se acaba en casa y va a la lista: «Cereal», «Soda», «Papel higiénico». Sus opciones (productos) son las marcas
 * y presentaciones que se aceptan, en orden de preferencia (orden 0 = la favorita); al comprar se lleva una sola.
 * "margen" = cuánto % más se paga por una opción de más arriba antes de sugerir la más barata (vacío = siempre la más barata).
 */
#[Fillable(['user_id', 'nombre', 'categoria_despensa_id', 'importancia', 'duracion', 'cantidad_ideal', 'avisar_cuando', 'en_casa',
    'por_acabarse', 'vence_el', 'despensa_actualizada_at', 'margen', 'notas', 'activo'])]
class Articulo extends Model
{
    use PerteneceAHogar;

    /** Valores fijos: los usa la lógica (prioridad en la lista y vencimiento). */
    public const IMPORTANCIAS = ['basico' => 'Básico (no puede faltar)', 'ocasional' => 'De vez en cuando'];

    public const DURACIONES = ['perecedero' => 'Perecedero (se vence)', 'duradero' => 'Duradero'];

    protected $table = 'articulos';

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'cantidad_ideal' => 'integer', 'avisar_cuando' => 'integer', 'en_casa' => 'integer',
            'por_acabarse' => 'boolean', 'vence_el' => 'date', 'despensa_actualizada_at' => 'datetime', 'margen' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaDespensa::class, 'categoria_despensa_id');
    }

    /** Las opciones aceptadas, la favorita primero. */
    public function opciones(): HasMany
    {
        return $this->hasMany(Producto::class)->orderBy('orden')->orderBy('id');
    }

    public function esBasico(): bool
    {
        return $this->importancia === 'basico';
    }

    /** La foto de su opción favorita que tenga foto (para la lista), o null. */
    public function urlFoto(bool $api = false): ?string
    {
        return $this->opciones->firstWhere('foto', '!=', null)?->urlFoto($api);
    }
}
