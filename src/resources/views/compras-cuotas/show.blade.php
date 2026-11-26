@php($simbolo = auth()->user()->monedaPreferida?->simbolo ?? '$')
@php($dinero = fn ($v) => $simbolo.' '.number_format((float) $v, 2))
@php($m = $plan['movimiento'])
@php($estados = ['pagada' => ['Pagada', 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300'], 'facturada' => ['En el estado de cuenta', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'], 'por_facturar' => ['Por facturar', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300']])
<x-app-layout>
    <x-slot name="header"><h1>{{ $m->descripcion }}</h1></x-slot>
    <div class="max-w-7xl mx-auto space-y-6" x-data x-on:refresh-table.window="window.location.reload()">
        <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg bg-white p-6 shadow dark:bg-gray-800">
            <div>
                <p class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ $m->descripcion }}</p>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $m->tarjeta->nombre }} · {{ $plan['plazo'] }} cuotas de {{ $dinero($plan['cuota']) }} · registrada el {{ $m->fecha->format('d/m/Y') }}</p>
                @if ($plan['previas'] > 0)
                    <p class="text-xs text-gray-500 dark:text-gray-400">Se registró a medio plan: las primeras {{ $plan['previas'] }} cuotas ya estaban pagadas ({{ $dinero($plan['pagado_antes']) }}).</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                <x-secondary-button type="button" onclick="window.location='{{ route('compras-cuotas.index') }}'">Todas las compras</x-secondary-button>
                <x-secondary-button type="button" onclick="window.location='{{ route('tarjetas.show', $m->tarjeta_credito_id) }}'">Ver la tarjeta</x-secondary-button>
                @can('tarjetas.edit')
                    <x-primary-button type="button" x-on:click="$dispatch('load-plan-modal-form', '{{ route('compras-cuotas.plan.edit', $m->id) }}'); $dispatch('open-modal', 'plan-modal')">Datos del plan</x-primary-button>
                @endcan
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['Total de la compra', $dinero($plan['total']), $plan['plazo'].' cuotas'],
                ['Pagado', $dinero($plan['pagado']), $plan['pagadas'].' de '.$plan['plazo'].' cuotas'],
                ['Debo', $dinero($plan['debo']), ($plan['facturado_pendiente'] > 0 ? $dinero($plan['facturado_pendiente']).' ya en el estado de cuenta · ' : '').$dinero($plan['por_facturar']).' por facturar'],
                ['Termina', $plan['termina'] ? \Carbon\Carbon::parse($plan['termina'])->format('d/m/Y') : '—', 'fecha límite de la última cuota'],
            ] as [$label, $valor, $nota])
                <div class="rounded-lg bg-white p-4 shadow dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</p>
                    <p class="mt-1 text-xl font-semibold text-gray-900 dark:text-gray-100">{{ $valor }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $nota }}</p>
                </div>
            @endforeach
        </div>

        @if ($plan['deuda'])
            @php($deuda = $plan['deuda'])
            @php($vencido = app(\App\Services\DeudorService::class)->vencido($deuda))
            <a href="{{ route('contactos.show', $deuda->contacto_id) }}" class="block rounded-lg bg-primary-50 px-6 py-4 text-sm text-primary-800 hover:ring-2 hover:ring-primary-200 dark:bg-gray-800 dark:text-primary-300">
                Esta compra te la debe <strong>{{ $deuda->contacto->nombreCompleto() }}</strong>: te ha pagado {{ $dinero($deuda->pagado()) }} y te debe {{ $dinero($deuda->pendiente()) }}{{ $vencido > 0 ? ' ('.$dinero($vencido).' ya vencido)' : '' }}.
                Lo que te pague o adelante no cambia lo que tú le debes a la tarjeta. Ver sus cuotas →
            </a>
        @endif

        <section class="overflow-hidden rounded-lg bg-white shadow dark:bg-gray-800">
            <h2 class="border-b border-gray-200 px-6 py-4 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100">Cuotas</h2>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-cabecera text-left text-xs uppercase text-gray-600 dark:bg-gray-700/50 dark:text-gray-400">
                        <tr><th class="px-6 py-3">Cuota</th><th class="px-6 py-3">Corte</th><th class="px-6 py-3">Se paga el</th><th class="px-6 py-3 text-right">Monto</th><th class="px-6 py-3">Estado</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @if ($plan['previas'] > 0)
                            <tr class="text-gray-500 dark:text-gray-400"><td class="px-6 py-2">1 a {{ $plan['previas'] }}</td><td class="px-6 py-2" colspan="2">antes de registrarla</td><td class="whitespace-nowrap px-6 py-2 text-right">{{ $dinero($plan['pagado_antes']) }}</td><td class="px-6 py-2"><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $estados['pagada'][1] }}">Pagadas</span></td></tr>
                        @endif
                        @foreach ($plan['cuotas'] as $c)
                            <tr class="text-gray-700 dark:text-gray-300">
                                <td class="px-6 py-2">{{ $c['numero'] }} de {{ $plan['plazo'] }}</td>
                                <td class="whitespace-nowrap px-6 py-2">{{ \Carbon\Carbon::parse($c['fecha_corte'])->format('d/m/Y') }}</td>
                                <td class="whitespace-nowrap px-6 py-2">{{ \Carbon\Carbon::parse($c['fecha_limite'])->format('d/m/Y') }}</td>
                                <td class="whitespace-nowrap px-6 py-2 text-right">{{ $dinero($c['monto']) }}</td>
                                <td class="px-6 py-2"><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $estados[$c['estado']][1] }}">{{ $estados[$c['estado']][0] }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    <x-ajax-modal name="plan" />
</x-app-layout>
