<?php

namespace App\Services;

use App\Models\Articulo;
use App\Models\ListaCompraItem;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Artículos de la despensa («Cereal», «Soda») y el orden de sus opciones.
 *
 *  - Lista: básicos primero, luego por categoría y nombre. Los archivados solo se ven con su filtro.
 *  - Eliminar uno con historial (precios o listas de compras) lo archiva para no perderlo; sin historial se borra con sus opciones.
 */
class ArticuloService
{
    public function __construct(private readonly DespensaService $despensa, private readonly ProductoService $productos) {}

    public function crear(User $user, array $data): Articulo
    {
        return $user->articulos()->create($data + ['user_id' => $user->id, 'activo' => true]);
    }

    public function actualizar(Articulo $articulo, array $data): Articulo
    {
        $articulo->update($data);

        return $articulo;
    }

    /** Devuelve true si se borró, false si se archivó (tenía historial). */
    public function eliminar(Articulo $articulo): bool
    {
        $ids = $articulo->opciones()->pluck('id');
        $historial = Precio::whereIn('producto_id', $ids)->exists() || ListaCompraItem::where('articulo_id', $articulo->id)->exists();
        if ($historial) {
            $articulo->update(['activo' => false]);

            return false;
        }
        DB::transaction(function () use ($articulo) {
            $articulo->opciones()->get()->each(fn (Producto $p) => $this->productos->eliminar($p));
            $articulo->delete();
        });

        return true;
    }

    /**
     * El orden de preferencia de sus opciones: los ids en orden (la favorita primero). Tienen que ser todas las suyas.
     *
     * @param  list<int>  $ids
     */
    public function ordenar(Articulo $articulo, array $ids): Articulo
    {
        $suyas = $articulo->opciones()->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $ids = array_map('intval', $ids);
        $ordenadas = $ids;
        sort($ordenadas);
        if ($ordenadas !== $suyas) {
            throw ValidationException::withMessages(['productos' => 'Envía todas las opciones del artículo, cada una una vez.']);
        }
        DB::transaction(function () use ($ids) {
            foreach ($ids as $orden => $id) {
                Producto::whereKey($id)->update(['orden' => $orden]);
            }
        });

        return $articulo->load('opciones');
    }

    /**
     * @param  array{buscar?: ?string, categoria?: ?int, importancia?: ?string, archivados?: bool, faltan?: bool}  $filtros
     * @return Collection<int, Articulo>
     */
    public function lista(User $user, array $filtros = []): Collection
    {
        $buscar = mb_strtolower(trim((string) ($filtros['buscar'] ?? '')));

        return $user->articulos()->with(['categoria', 'opciones.articulo'])
            ->where('activo', ! ($filtros['archivados'] ?? false))
            ->when($buscar !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw('LOWER(nombre) LIKE ?', ["%{$buscar}%"])
                ->orWhereHas('opciones', fn ($q) => $q->where(fn ($q) => $q->whereRaw("LOWER(COALESCE(nombre, '')) LIKE ?", ["%{$buscar}%"])
                    ->orWhereRaw("LOWER(COALESCE(marca, '')) LIKE ?", ["%{$buscar}%"])->orWhere('codigo_barras', $buscar)))))
            ->when($filtros['categoria'] ?? null, fn ($q, $id) => $q->where('categoria_despensa_id', $id))
            ->when(isset(Articulo::IMPORTANCIAS[$filtros['importancia'] ?? '']), fn ($q) => $q->where('importancia', $filtros['importancia']))
            ->get()
            ->when($filtros['faltan'] ?? false, fn ($c) => $c->filter(fn (Articulo $a) => $this->despensa->falta($a)))
            ->sortBy(fn (Articulo $a) => [$a->esBasico() ? 0 : 1, $a->categoria->orden, mb_strtolower($a->categoria->nombre), mb_strtolower($a->nombre)])
            ->values();
    }

    /** Cuántos faltan y cuántos vencen pronto (o ya vencieron), de los que se compran. */
    public function resumen(User $user): array
    {
        $articulos = $user->articulos()->where('activo', true)->get();
        $hoy = $this->despensa->hoy($user);

        return [
            'faltan' => $articulos->filter(fn (Articulo $a) => $this->despensa->falta($a))->count(),
            'por_vencer' => $articulos->filter(fn (Articulo $a) => $this->despensa->vencimiento($a, $hoy)['aviso'] ?? false)->count(),
        ];
    }
}
