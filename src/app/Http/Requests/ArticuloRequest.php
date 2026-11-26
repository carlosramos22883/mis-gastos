<?php

namespace App\Http\Requests;

use App\Models\Articulo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Datos de un artículo de la despensa («Cereal»), web y API. No se repite el nombre en el hogar.
 * "margen" = % que se paga de más por una opción de más arriba (vacío = siempre la más barata).
 */
class ArticuloRequest extends FormRequest
{
    public function authorize(): bool
    {
        $registro = $this->route('articulo');
        abort_if($registro && ! $registro->esDelHogar($this->user()), 404); // de otro hogar: 404 antes de validar

        return true; // los permisos se verifican en la ruta (can:despensa.*)
    }

    protected function prepareForValidation(): void
    {
        $limpio = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $this->merge(['margen' => $limpio(str_replace('%', '', (string) $this->input('margen')))]);
    }

    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:100'],
            'categoria_despensa_id' => ['required', 'integer', Rule::exists('categorias_despensa', 'id')->where('activo', true)],
            'importancia' => ['required', Rule::in(array_keys(Articulo::IMPORTANCIAS))],
            'duracion' => ['required', Rule::in(array_keys(Articulo::DURACIONES))],
            'cantidad_ideal' => ['nullable', 'integer', 'min:1', 'max:999'],
            'avisar_cuando' => ['nullable', 'integer', 'min:0', 'max:999', 'lt:cantidad_ideal'],
            'en_casa' => ['nullable', 'integer', 'min:0', 'max:999'],
            'vence_el' => ['nullable', 'date_format:Y-m-d'],
            'margen' => ['nullable', 'integer', 'min:0', 'max:100'],
            'notas' => ['nullable', 'string', 'max:1000'],
            'activo' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'avisar_cuando.lt' => 'El aviso tiene que ser menor que la cantidad ideal.',
            'margen.integer' => 'El margen es un porcentaje entero (ej. 10).',
            'margen.max' => 'El margen va de 0 a 100 %.',
        ];
    }

    public function attributes(): array
    {
        return ['nombre' => 'nombre', 'categoria_despensa_id' => 'categoría', 'cantidad_ideal' => 'cantidad ideal', 'en_casa' => 'cuántos hay en casa',
            'vence_el' => 'vence el', 'avisar_cuando' => 'avisar cuando queden', 'margen' => 'margen'];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $articulo = $this->route('articulo');
            $repetido = $this->user()->articulos()->when($articulo, fn ($q) => $q->whereKeyNot($articulo->id))
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower(trim($this->input('nombre')))])->exists();
            if ($repetido) {
                $validator->errors()->add('nombre', 'Ya tienes «'.trim($this->input('nombre')).'» en la despensa. Agrégale ahí otra opción.');
            }
        }];
    }

    public function datos(): array
    {
        $data = $this->validated();
        $data['nombre'] = trim($data['nombre']);
        $data['en_casa'] = isset($data['en_casa']) ? (int) $data['en_casa'] : null;
        $data['margen'] = isset($data['margen']) ? (int) $data['margen'] : null;
        // Solo los perecederos con algo en casa llevan vencimiento
        if ($data['duracion'] !== 'perecedero' || $data['en_casa'] === 0) {
            $data['vence_el'] = null;
        }
        if ($this->has('activo') || $this->isMethod('post')) {
            $data['activo'] = $this->boolean('activo', true);
        }

        return $data;
    }
}
