@php($editing = isset($articulo))
<form x-data="ajaxForm(async function(data) {
        $dispatch('close-modal', 'producto-modal');
        await showAlert('success', '¡Listo!', data.message);
        if (data.articulo_id) { $dispatch('load-producto-modal-form', '{{ route('productos.create') }}?articulo=' + data.articulo_id); $dispatch('open-modal', 'producto-modal'); }
        else window.dispatchEvent(new CustomEvent('refresh-table', { detail: data }));
    })"
    @submit.prevent="submit" method="POST" action="{{ $editing ? route('articulos.update', $articulo) : route('articulos.store') }}" class="space-y-4" novalidate>
    @csrf @if ($editing) @method('PUT') @endif
    <div class="flex items-center justify-between">
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ $editing ? 'Editar '.mb_strtolower($articulo->nombre) : 'Agregar a la despensa' }}</h2>
        <button type="button" x-on:click="$dispatch('close-modal', 'producto-modal')" class="text-gray-400 hover:text-gray-500" aria-label="Cerrar">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
        </button>
    </div>
    @unless ($editing)
        <p class="text-sm text-gray-600 dark:text-gray-300">Escribe lo que se acaba en casa, en general: «Cereal», «Soda», «Papel higiénico». Después le agregas las marcas y presentaciones que aceptas.</p>
    @endunless
    <x-floating-input id="nombre" label="¿Qué es? (ej. Cereal)" maxlength="100" :value="$articulo->nombre ?? ''" required />
    <div class="grid gap-4 sm:grid-cols-3">
        <x-floating-select id="categoria_despensa_id" label="Categoría" :allowEmpty="false" :options="\App\Models\Catalogos\CategoriaDespensa::opciones($articulo->categoria_despensa_id ?? null)"
            :value="$articulo->categoria_despensa_id ?? \App\Models\Catalogos\CategoriaDespensa::predeterminado()" required />
        <x-floating-select id="importancia" label="Importancia" :allowEmpty="false" :options="\App\Models\Articulo::IMPORTANCIAS" :value="$articulo->importancia ?? 'basico'" required />
        <x-floating-select id="duracion" label="Duración" :allowEmpty="false" :options="\App\Models\Articulo::DURACIONES" :value="$articulo->duracion ?? 'duradero'" required />
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
        <x-floating-input id="en_casa" type="number" min="0" max="999" inputmode="numeric" label="Cuántos hay en casa ahora (opcional)" :value="$articulo->en_casa ?? ''" />
        <div x-data="{ perecedero: {{ ($articulo->duracion ?? 'duradero') === 'perecedero' ? 'true' : 'false' }} }" x-init="document.getElementById('duracion').addEventListener('change', (e) => perecedero = e.target.value === 'perecedero')">
            <div x-show="perecedero" x-cloak>
                <x-floating-date id="vence_el" label="Vence el (opcional)" :value="isset($articulo) ? $articulo->vence_el?->toDateString() : ''" :max="now()->addYears(5)" />
            </div>
            <p x-show="!perecedero" class="pt-3 text-xs text-gray-500 dark:text-gray-400">Lo duradero no lleva fecha de vencimiento.</p>
        </div>
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
        <x-floating-input id="cantidad_ideal" type="number" min="1" max="999" inputmode="numeric" label="Cuántos tener en casa (opcional)" :value="$articulo->cantidad_ideal ?? ''" />
        <x-floating-input id="avisar_cuando" type="number" min="0" max="999" inputmode="numeric" label="Avisar cuando queden (opcional)" :value="$articulo->avisar_cuando ?? ''" />
    </div>
    <div>
        <x-floating-input id="margen" type="number" min="0" max="100" inputmode="numeric" label="Pago hasta este % más por la de más arriba (opcional)" :value="$articulo->margen ?? ''" />
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Vacío: te sugerimos siempre la opción más barata (si empatan, la de más arriba). Con 10, cada opción le gana a la que está debajo mientras no cueste más de 10 % más (comparando por gramo o litro).</p>
    </div>
    <x-floating-input id="notas" label="Notas (opcional)" maxlength="1000" :value="$articulo->notas ?? ''" />
    @if ($editing)
        <x-checkbox name="activo" sinMarcar="0" :checked="$articulo->activo" ayuda="Desmárcalo si ya no lo compras: sale de la despensa sin perder su historial.">Lo sigo comprando</x-checkbox>
    @endif
    <div class="flex justify-end gap-3">
        <x-secondary-button type="button" x-on:click="$dispatch('close-modal', 'producto-modal')">Cancelar</x-secondary-button>
        <x-primary-button type="submit" x-bind:disabled="loading">{{ $editing ? 'Guardar' : 'Siguiente: sus opciones' }}</x-primary-button>
    </div>
</form>
