<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAHogar;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una opción aceptada de un artículo: «Zucaritas 860 g» de «Cereal». La presentación (cantidad + unidad) permite comparar
 * precios entre opciones y paquetes distintos (por gramo, mililitro o unidad). Sin nombre, se llama como su artículo
 * («Papel higiénico Scott 40 unidades»). "orden" = preferencia (0 = la favorita). La foto va al disco privado.
 */
#[Fillable(['user_id', 'articulo_id', 'orden', 'nombre', 'marca', 'cantidad', 'unidad', 'foto', 'codigo_barras', 'notas'])]
class Producto extends Model
{
    use PerteneceAHogar;

    /** Valores fijos: los usa la lógica (precio por gramo, mililitro o unidad). */
    public const UNIDADES = ['g' => 'g', 'kg' => 'kg', 'lb' => 'lb', 'oz' => 'oz', 'ml' => 'ml', 'l' => 'L', 'unidad' => 'unidades'];

    /** Factor a la unidad base y su medida. */
    public const BASES = ['g' => [1, 'masa'], 'kg' => [1000, 'masa'], 'lb' => [453.592, 'masa'], 'oz' => [28.3495, 'masa'],
        'ml' => [1, 'volumen'], 'l' => [1000, 'volumen'], 'unidad' => [1, 'unidades']];

    protected $table = 'productos';

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:3', 'orden' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(Articulo::class);
    }

    /** «140 g», «1 L», «12 unidades» (o vacío). */
    public function presentacion(): string
    {
        if ($this->cantidad === null || $this->unidad === null) {
            return '';
        }
        $cantidad = rtrim(rtrim(number_format((float) $this->cantidad, 3, '.', ''), '0'), '.');
        if ($this->unidad === 'unidad') {
            return $cantidad.' '.((float) $this->cantidad === 1.0 ? 'unidad' : 'unidades');
        }

        return $cantidad.' '.self::UNIDADES[$this->unidad];
    }

    /** «Zucaritas 860 g»; sin nombre, el de su artículo: «Papel higiénico Scott 40 unidades». */
    public function nombreCompleto(): string
    {
        return trim(implode(' ', array_filter([$this->nombre ?: $this->articulo?->nombre, $this->marca, $this->presentacion()])));
    }

    /** Lo que distingue a la opción dentro de su artículo: «Zucaritas · 860 g», «Scott · 40 unidades». */
    public function nombreOpcion(): string
    {
        return implode(' · ', array_filter([$this->nombre, $this->marca, $this->presentacion()])) ?: ($this->articulo?->nombre ?? '');
    }

    /** Cantidad en la unidad base de su medida (g, ml o unidades) y la medida; null sin presentación. @return array{0: float, 1: string}|null */
    public function medida(): ?array
    {
        if ($this->cantidad === null || $this->unidad === null) {
            return null;
        }
        [$factor, $medida] = self::BASES[$this->unidad];

        return [(float) $this->cantidad * $factor, $medida];
    }

    /** URL de la foto (servida solo a miembros del hogar), o null. */
    public function urlFoto(bool $api = false): ?string
    {
        return $this->foto ? route($api ? 'api.productos.foto' : 'productos.foto', ['producto' => $this->id, 'v' => substr(md5($this->foto), 0, 8)]) : null;
    }

    /** Ligas con su producto en las tiendas en línea (una por fuente). */
    public function enLinea(): HasMany
    {
        return $this->hasMany(ProductoEnLinea::class);
    }
}
