@php($simbolo = auth()->user()->monedaPreferida?->simbolo ?? '$')
<form x-data="ajaxForm(async function(data) { $dispatch('close-modal', 'plan-modal'); await showAlert('success', '¡Éxito!', data.message); window.dispatchEvent(new CustomEvent('refresh-table', { detail: data })); })"
    @submit.prevent="submit" method="POST" action="{{ route('compras-cuotas.plan.update', $compra->id) }}" class="space-y-4" novalidate>
    @csrf
    @method('PUT')
    <div class="flex items-center justify-between">
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">Datos del plan</h2>
        <button type="button" x-on:click="$dispatch('close-modal', 'plan-modal')" class="text-gray-400 hover:text-gray-500">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
        </button>
    </div>
    <p class="rounded-lg bg-primary-50 px-4 py-3 text-sm text-primary-700 dark:bg-gray-700 dark:text-primary-300">
        <strong>{{ $compra->descripcion }}</strong>: registrada con {{ $compra->cuotas }} cuotas por {{ $simbolo }} {{ number_format((float) $compra->monto, 2) }}.
        Si la registraste a medio plan, anota cuántas cuotas ya se habían pagado y el plazo del banco (están en el estado de cuenta, por ejemplo «20/36»). Solo sirve para ver el total y lo pagado: no cambia lo que se cobra en la tarjeta.
    </p>
    <div class="grid gap-4 sm:grid-cols-2">
        <x-floating-input id="cuotas_previas" type="number" label="Cuotas ya pagadas antes" min="0" :value="$compra->cuotas_previas" />
        <x-floating-input id="plazo_original" type="number" label="Plazo del banco (cuotas)" min="2" :value="$compra->plazo_original ?? $compra->plazo()" />
    </div>
    <x-floating-money id="monto_original" label="Monto original (opcional)" :symbol="$simbolo" :value="$compra->monto_original" />
    <p class="-mt-2 text-xs text-gray-500 dark:text-gray-400">El «monto de desembolso» del estado de cuenta. Vacío: se calcula con las cuotas.</p>
    <div class="flex justify-end gap-3">
        <x-secondary-button type="button" x-on:click="$dispatch('close-modal', 'plan-modal')">Cancelar</x-secondary-button>
        <x-primary-button type="submit" x-bind:disabled="loading">Guardar</x-primary-button>
    </div>
</form>
