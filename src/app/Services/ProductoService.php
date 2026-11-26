<?php

namespace App\Services;

use App\Models\Articulo;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Opciones de un artículo (productos): marca, presentación, foto, código de barras, precios y ligas en línea.
 *
 *  - Una opción nueva (o que se pasa a otro artículo) queda al final del orden de preferencia.
 *  - La foto va al disco privado ("local") y solo se sirve a miembros del hogar (ruta productos.foto).
 */
class ProductoService
{
    public const DISCO = 'local';

    public function crear(User $user, Articulo $articulo, array $data, ?UploadedFile $foto = null): Producto
    {
        $producto = $user->productos()->create($data + ['user_id' => $user->id, 'articulo_id' => $articulo->id, 'orden' => $this->siguienteOrden($articulo)]);
        if ($foto) {
            $this->guardarFoto($producto, $foto);
        }

        return $producto;
    }

    public function actualizar(Producto $producto, array $data, ?UploadedFile $foto = null, bool $quitarFoto = false): Producto
    {
        if (isset($data['articulo_id']) && (int) $data['articulo_id'] !== $producto->articulo_id) {
            $data['orden'] = $this->siguienteOrden(Articulo::findOrFail($data['articulo_id']));
        }
        $producto->update($data);
        if ($foto) {
            $this->guardarFoto($producto, $foto);
        } elseif ($quitarFoto) {
            $this->borrarFoto($producto);
            $producto->update(['foto' => null]);
        }

        return $producto;
    }

    public function eliminar(Producto $producto): void
    {
        $this->borrarFoto($producto);
        $producto->delete();
    }

    private function siguienteOrden(Articulo $articulo): int
    {
        $max = Producto::where('articulo_id', $articulo->id)->max('orden');

        return $max === null ? 0 : (int) $max + 1;
    }

    private function guardarFoto(Producto $producto, UploadedFile $foto): void
    {
        $this->borrarFoto($producto);
        $ruta = $foto->store("productos/{$producto->hogar_id}", self::DISCO);
        $producto->update(['foto' => $ruta]);
    }

    private function borrarFoto(Producto $producto): void
    {
        if ($producto->foto && Storage::disk(self::DISCO)->exists($producto->foto)) {
            Storage::disk(self::DISCO)->delete($producto->foto);
        }
    }
}
