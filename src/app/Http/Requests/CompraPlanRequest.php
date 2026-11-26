<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Datos del plan del banco de una compra en cuotas registrada a medio plan (web y API). */
class CompraPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // el permiso se revisa en la ruta (can:tarjetas.edit)
    }

    public function rules(): array
    {
        return [
            'cuotas_previas' => ['nullable', 'integer', 'min:0', 'max:600'],
            'plazo_original' => ['nullable', 'integer', 'min:2', 'max:600'],
            'monto_original' => ['nullable', 'numeric', 'gt:0', 'regex:/^\d+(?:\.\d{1,2})?$/'],
        ];
    }

    public function attributes(): array
    {
        return ['cuotas_previas' => 'cuotas ya pagadas', 'plazo_original' => 'plazo del banco', 'monto_original' => 'monto original'];
    }
}
