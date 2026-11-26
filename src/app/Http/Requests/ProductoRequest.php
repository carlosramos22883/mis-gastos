<?php

namespace App\Http\Requests;

use App\Models\Producto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Datos de una opción de un artículo (web y API): nombre (opcional: sin él se llama como su artículo), marca,
 * presentación, código de barras y foto (opcional, máx. 4 MB; "quitar_foto" la elimina). "articulo_id" la pasa a otro
 * artículo. En el artículo no se repite la misma opción (nombre + marca + presentación), ni en el hogar el código de barras.
 */
class ProductoRequest extends FormRequest
{
    public function authorize(): bool
    {
        $registro = $this->route('producto');
        abort_if($registro && ! $registro->esDelHogar($this->user()), 404); // de otro hogar: 404 antes de validar

        return true; // los permisos se verifican en la ruta (can:despensa.*)
    }

    protected function prepareForValidation(): void
    {
        $limpio = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $this->merge([
            'nombre' => $limpio($this->input('nombre')),
            'marca' => $limpio($this->input('marca')),
            'codigo_barras' => $limpio(preg_replace('/\s+/', '', (string) $this->input('codigo_barras'))),
            'cantidad' => $limpio(str_replace(',', '.', (string) $this->input('cantidad'))),
            'unidad' => $limpio($this->input('unidad')),
        ]);
    }

    public function rules(): array
    {
        return [
            'articulo_id' => [$this->isMethod('post') ? 'required' : 'sometimes', 'integer'],
            'nombre' => ['nullable', 'string', 'max:100'],
            'marca' => ['nullable', 'string', 'max:80'],
            'cantidad' => ['nullable', 'required_with:unidad', 'numeric', 'gt:0', 'max:999999'],
            'unidad' => ['nullable', 'required_with:cantidad', Rule::in(array_keys(Producto::UNIDADES))],
            'codigo_barras' => ['nullable', 'regex:/^\d{8,14}$/'],
            'notas' => ['nullable', 'string', 'max:1000'],
            'foto' => ['nullable', 'image', 'max:4096'],
            'quitar_foto' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'codigo_barras.regex' => 'El código de barras lleva de 8 a 14 números.',
            'cantidad.required_with' => 'Escribe la cantidad de la presentación.',
            'unidad.required_with' => 'Elige la unidad de la presentación.',
        ];
    }

    public function attributes(): array
    {
        return ['articulo_id' => 'artículo', 'nombre' => 'nombre', 'marca' => 'marca', 'cantidad' => 'cantidad', 'unidad' => 'unidad', 'codigo_barras' => 'código de barras', 'foto' => 'foto'];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $producto = $this->route('producto');
            $articuloId = $this->has('articulo_id') ? (int) $this->input('articulo_id') : $producto?->articulo_id;
            if (! $this->user()->articulos()->whereKey($articuloId)->exists()) {
                $validator->errors()->add('articulo_id', 'Elige un artículo de tu despensa.');

                return;
            }
            $otros = fn () => $this->user()->productos()->when($producto, fn ($q) => $q->whereKeyNot($producto->id));

            if ($this->input('codigo_barras') && $otros()->where('codigo_barras', $this->input('codigo_barras'))->exists()) {
                $validator->errors()->add('codigo_barras', 'Ya tienes una opción con ese código de barras.');
            }
            $repetido = $otros()->where('articulo_id', $articuloId)
                ->whereRaw("LOWER(COALESCE(nombre, '')) = ?", [mb_strtolower((string) $this->input('nombre'))])
                ->whereRaw("LOWER(COALESCE(marca, '')) = ?", [mb_strtolower((string) $this->input('marca'))])
                ->where(fn ($q) => $this->input('cantidad') === null ? $q->whereNull('cantidad') : $q->where('cantidad', $this->input('cantidad')))
                ->where(fn ($q) => $this->input('unidad') === null ? $q->whereNull('unidad') : $q->where('unidad', $this->input('unidad')))
                ->exists();
            if ($repetido) {
                $validator->errors()->add('nombre', 'Esa opción ya está, con la misma marca y presentación.');
            }
        }];
    }

    public function datos(): array
    {
        $data = Arr::except($this->validated(), ['foto', 'quitar_foto']);
        if (array_key_exists('nombre', $data) && $data['nombre'] !== null) {
            $data['nombre'] = trim($data['nombre']);
        }

        return $data;
    }
}
