@php($simbolo = auth()->user()->monedaPreferida?->simbolo ?? '$')
@php($sugerido = $contacto->vencido > 0 ? $contacto->vencido : $contacto->pendiente)
<form x-data="ajaxForm(async function(data) { $dispatch('close-modal', 'pago-modal'); await showAlert('success', '¡Éxito!', data.message); window.dispatchEvent(new CustomEvent('refresh-table', { detail: data })); })"
    @submit.prevent="submit" method="POST" action="{{ route('contactos.pagos.store', $contacto) }}" class="space-y-4" novalidate>
    @csrf
    <div class="flex items-center justify-between">
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">Pago de {{ $contacto->nombreCompleto() }}</h2>
        <button type="button" x-on:click="$dispatch('close-modal', 'pago-modal')" class="text-gray-400 hover:text-gray-500">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
        </button>
    </div>
    <p class="rounded-lg bg-primary-50 px-4 py-3 text-sm text-primary-700 dark:bg-gray-700 dark:text-primary-300">
        Te debe <strong>{{ $simbolo }} {{ number_format($contacto->pendiente, 2) }}</strong>@if ($contacto->vencido > 0 && $contacto->vencido < $contacto->pendiente); ya vencido: <strong>{{ $simbolo }} {{ number_format($contacto->vencido, 2) }}</strong>@endif.
        @if ($contacto->a_favor > 0) Tiene <strong>{{ $simbolo }} {{ number_format($contacto->a_favor, 2) }}</strong> a su favor. @endif
        Todo entra como un solo ingreso.
    </p>

    {{-- Cómo se reparte: automático (lo vencido primero) o a mano; lo que sobra, regalo o a su favor --}}
    <div class="space-y-4" x-data="{
            total: {{ (float) $sugerido }},
            modo: 'auto',
            pendiente: {{ (float) $contacto->pendiente }},
            deudas: {{ \Illuminate\Support\Js::from($abiertas->map(fn ($d) => $d + ['sel' => false, 'monto' => '', 'cuantas' => '1', 'cuales' => 'proximas'])) }},
            num(v) { const n = parseFloat(String(v ?? '').replace(/,/g, '')); return isNaN(n) ? 0 : n },
            r2(v) { return Math.round(v * 100) / 100 },
            montoDe(d) {
                if (d.cuotas.length && d.cuantas !== 'otro') {
                    const lista = d.cuales === 'ultimas' ? [...d.cuotas].reverse() : d.cuotas;
                    return this.r2(lista.slice(0, parseInt(d.cuantas)).reduce((s, c) => s + c.falta, 0));
                }
                return this.r2(this.num(d.monto));
            },
            get elegidas() { return this.deudas.filter(d => d.sel && this.montoDe(d) > 0) },
            get asignado() { return this.modo === 'auto' ? Math.min(this.total, this.pendiente) : this.r2(this.elegidas.reduce((s, d) => s + this.montoDe(d), 0)) },
            get sobra() { return this.r2(this.total - this.asignado) },
            dinero(v) { return '{{ $simbolo }} ' + Number(v).toFixed(2) },
        }">
        <div class="grid gap-4 sm:grid-cols-2">
            <x-floating-money id="monto" label="Monto que te pasó" :symbol="$simbolo" :value="$sugerido" required x-on:input="total = num($event.target.value)" x-on:blur="total = num($event.target.value)" />
            <x-floating-date id="fecha" label="Fecha" :value="now(auth()->user()->zona_horaria)" :max="now(auth()->user()->zona_horaria)" required />
        </div>
        <x-floating-select id="destino" label="¿A dónde entró el dinero?" :allowEmpty="false" :options="$destinos" value="efectivo" required />

        @if ($abiertas->isNotEmpty())
            <div class="flex gap-2 text-sm" role="radiogroup" aria-label="Cómo repartir el pago">
                <label class="flex flex-1 cursor-pointer items-center justify-center gap-2 rounded-lg border px-3 py-2" :class="modo === 'auto' ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-gray-700 dark:text-primary-300' : 'border-gray-300 dark:border-gray-600 dark:text-gray-300'">
                    <input type="radio" class="sr-only" value="auto" x-model="modo"> Repartir automático
                </label>
                <label class="flex flex-1 cursor-pointer items-center justify-center gap-2 rounded-lg border px-3 py-2" :class="modo === 'manual' ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-gray-700 dark:text-primary-300' : 'border-gray-300 dark:border-gray-600 dark:text-gray-300'">
                    <input type="radio" class="sr-only" value="manual" x-model="modo"> Repartirlo yo
                </label>
            </div>
        @endif

        <div x-show="modo === 'auto'" class="space-y-4">
            <p class="text-xs text-gray-500 dark:text-gray-400">Cubre primero lo vencido, de la deuda más antigua a la más reciente.</p>
            @if ($abiertas->count() > 1)
                <select name="deuda_id" x-bind:disabled="modo !== 'auto'" class="w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" aria-label="Aplicar a">
                    <option value="">A todas, de la más antigua a la más reciente</option>
                    @foreach ($abiertas as $d)<option value="{{ $d['id'] }}">Solo a «{{ $d['descripcion'] }}» · {{ $simbolo }} {{ number_format($d['pendiente'], 2) }}</option>@endforeach
                </select>
            @endif
            @if ($enCuotas)
                <select name="sobrante" x-bind:disabled="modo !== 'auto'" class="w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" aria-label="Lo que sobre, en las deudas en cuotas">
                    <option value="ultimas">Lo que sobre en las cuotas: adelantarlo a las últimas</option>
                    <option value="proximas">Lo que sobre en las cuotas: a las próximas</option>
                </select>
            @endif
        </div>

        <div x-show="modo === 'manual'" x-cloak class="space-y-2">
            <template x-for="d in deudas" :key="d.id">
                <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <label class="flex cursor-pointer items-start gap-3 text-sm text-gray-800 dark:text-gray-200">
                        <input type="checkbox" class="mt-0.5 rounded border-gray-300 text-primary-600" x-model="d.sel" x-on:change="if (d.sel && !d.cuotas.length && !d.monto) d.monto = (d.vencido > 0 ? d.vencido : d.pendiente).toFixed(2)">
                        <span class="flex-1"><span x-text="d.descripcion"></span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="'Debe ' + dinero(d.pendiente) + (d.vencido > 0 && d.vencido < d.pendiente ? ' · vencido ' + dinero(d.vencido) : '')"></span></span>
                        <strong x-show="d.sel" x-text="dinero(montoDe(d))"></strong>
                    </label>
                    <div x-show="d.sel" class="mt-2 grid gap-2 sm:grid-cols-2">
                        <template x-if="d.cuotas.length">
                            <select x-model="d.cuantas" class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" aria-label="Cuántas cuotas">
                                <template x-for="n in d.cuotas.length" :key="n"><option :value="String(n)" :selected="String(n) === d.cuantas" x-text="n + (n === 1 ? ' cuota' : ' cuotas')"></option></template>
                                <option value="otro" :selected="d.cuantas === 'otro'">Otro monto</option>
                            </select>
                        </template>
                        <template x-if="d.cuotas.length">
                            <select x-model="d.cuales" class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" aria-label="Qué cuotas">
                                <option value="proximas">Las próximas (desde la que toca)</option>
                                <option value="ultimas">Las últimas (adelanto)</option>
                            </select>
                        </template>
                        <template x-if="!d.cuotas.length || d.cuantas === 'otro'">
                            <input type="text" inputmode="decimal" x-model="d.monto" placeholder="0.00" class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" aria-label="Monto para esta deuda">
                        </template>
                    </div>
                </div>
            </template>
            <template x-for="(d, i) in elegidas" :key="'r' + d.id">
                <span>
                    <input type="hidden" :name="'reparto[' + i + '][deuda_id]'" :value="d.id" :disabled="modo !== 'manual'">
                    <input type="hidden" :name="'reparto[' + i + '][monto]'" :value="montoDe(d).toFixed(2)" :disabled="modo !== 'manual'">
                    <input type="hidden" :name="'reparto[' + i + '][adelanto]'" :value="d.cuotas.length && d.cuales === 'ultimas' ? 1 : 0" :disabled="modo !== 'manual'">
                </span>
            </template>
        </div>

        <p class="text-sm" :class="sobra < 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-600 dark:text-gray-300'">
            <span x-text="'Para deudas: ' + dinero(asignado) + ' de ' + dinero(total)"></span>
            <span x-show="sobra > 0" x-text="' · sobran ' + dinero(sobra)"></span>
            <span x-show="sobra < 0" x-text="' · faltan ' + dinero(-sobra) + ': lo repartido supera el pago'"></span>
        </p>
        <div x-show="sobra > 0" x-cloak>
            <select name="resto" x-bind:disabled="sobra <= 0" class="w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" aria-label="Lo que sobra">
                <option value="">¿Qué hago con lo que sobra?</option>
                <option value="regalo">Es un regalo o redondeo (se queda en el ingreso)</option>
                <option value="a_favor">Queda a su favor (se descuenta de lo próximo que deba)</option>
            </select>
        </div>
    </div>

    @include('hogar._quien', ['label' => '¿Quién recibió?'])
    <x-floating-input id="comentario" label="Comentario (opcional)" maxlength="1000" />
    <div class="flex justify-end gap-3">
        <x-secondary-button type="button" x-on:click="$dispatch('close-modal', 'pago-modal')">Cancelar</x-secondary-button>
        <x-primary-button type="submit" x-bind:disabled="loading">Registrar pago</x-primary-button>
    </div>
</form>
