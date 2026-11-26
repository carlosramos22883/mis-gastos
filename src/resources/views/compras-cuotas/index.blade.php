@php($simbolo = auth()->user()->monedaPreferida?->simbolo ?? '$')
@php($dinero = fn ($v) => $simbolo.' '.number_format((float) $v, 2))
<x-app-layout>
    <x-slot name="header"><h1>Compras en cuotas</h1></x-slot>
    <div class="max-w-7xl mx-auto space-y-6">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['Debo en cuotas', $dinero($totales['debo']), 'lo que falta pagar a las tarjetas', 'text-red-600 dark:text-red-400'],
                ['Total de las compras', $dinero($totales['total']), count($compras).' compra(s)', 'text-gray-900 dark:text-gray-100'],
                ['Ya pagado', $dinero($totales['pagado']), 'incluye lo pagado antes de registrarlas', 'text-green-600 dark:text-green-400'],
                ['Próximas cuotas', $dinero($totales['proximas']), 'la siguiente cuota de cada compra', 'text-gray-900 dark:text-gray-100'],
            ] as [$label, $valor, $nota, $color])
                <div class="rounded-lg bg-white p-4 shadow dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</p>
                    <p class="mt-1 text-xl font-semibold {{ $color }}">{{ $valor }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $nota }}</p>
                </div>
            @endforeach
        </div>

        <div class="flex justify-end">
            <x-secondary-button type="button" onclick="window.location='{{ route('compras-cuotas.index', $todas ? [] : ['todas' => 1]) }}'">{{ $todas ? 'Solo las que debo' : 'Ver también las terminadas' }}</x-secondary-button>
        </div>

        @forelse ($compras as $p)
            @php($m = $p['movimiento'])
            <a href="{{ route('compras-cuotas.show', $m->id) }}" class="block rounded-lg bg-white p-5 shadow hover:ring-2 hover:ring-primary-200 dark:bg-gray-800 dark:hover:ring-primary-800">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-semibold text-gray-900 dark:text-gray-100">{{ $m->descripcion }}</p>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            <span class="inline-block h-2.5 w-2.5 rounded-full" style="background: {{ $m->tarjeta->color ?? '#6B7280' }}"></span>
                            {{ $m->tarjeta->nombre }} · {{ $p['plazo'] }} cuotas de {{ $dinero($p['cuota']) }}
                            @if ($p['deuda']) · te la debe <strong>{{ $p['deuda']->contacto->nombreCompleto() }}</strong>@endif
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Debo</p>
                        <p class="text-lg font-semibold {{ $p['debo'] > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">{{ $dinero($p['debo']) }}</p>
                    </div>
                </div>
                <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700">
                    <div class="h-full rounded-full bg-primary-500" style="width: {{ $p['plazo'] ? $p['pagadas'] / $p['plazo'] * 100 : 0 }}%"></div>
                </div>
                <div class="mt-2 flex flex-wrap justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                    <span>{{ $p['pagadas'] }} de {{ $p['plazo'] }} pagadas · total {{ $dinero($p['total']) }} · pagado {{ $dinero($p['pagado']) }}</span>
                    <span>
                        @if ($p['proxima'])Próxima: cuota {{ $p['proxima']['numero'] }} de {{ $dinero($p['proxima']['monto']) }}, se paga el {{ \Carbon\Carbon::parse($p['proxima']['fecha_limite'])->format('d/m/Y') }}@endif
                        @if ($p['termina']) · termina {{ \Carbon\Carbon::parse($p['termina'])->format('m/Y') }}@endif
                    </span>
                </div>
            </a>
        @empty
            <div class="rounded-lg bg-white p-10 text-center shadow dark:bg-gray-800">
                <p class="text-gray-600 dark:text-gray-300">{{ $todas ? 'No hay compras en cuotas.' : 'No debes ninguna compra en cuotas.' }}</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Las compras en cuotas se registran en cada tarjeta, con «Registrar compra» y el número de cuotas.</p>
            </div>
        @endforelse
    </div>
</x-app-layout>
