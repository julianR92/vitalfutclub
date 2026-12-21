<x-app-layout>
    @php
        $colores = [
            'activa' => 'bg-green-100 text-green-800',
            'en_mora' => 'bg-yellow-100 text-yellow-800',
            'cancelacion_programada' => 'bg-yellow-100 text-yellow-800',
            'cancelada' => 'bg-red-100 text-red-800',
            'finalizada' => 'bg-gray-100 text-gray-800',
        ];
    @endphp

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg">
                <section class="bg-white dark:bg-gray-900">
                    <div class="container px-6 py-7 mx-auto">
                        <div class="bg-slate-100/50 py-1 px-3 border-solid border-b rounded-lg mb-4">
                            <x-titulo titulo="Débito automático"></x-titulo>
                        </div>

                        @if(session('success'))
                            <div class="bg-green-100 text-green-800 px-4 py-2 rounded mb-4">{{ session('success') }}</div>
                        @endif
                        @if(session('error'))
                            <div class="bg-red-100 text-red-800 px-4 py-2 rounded mb-4">{{ session('error') }}</div>
                        @endif

                        <div class="flex flex-col sm:flex-row gap-3 mb-4">
                            @foreach($estados as $clave => $nombre)
                                <a href="{{ route('suscripciones.index', ['estado' => $clave]) }}"
                                   class="px-3 py-1 rounded text-sm {{ $colores[$clave] ?? 'bg-gray-100 text-gray-800' }}">
                                    {{ $nombre }}: <b>{{ $resumen[$clave] ?? 0 }}</b>
                                </a>
                            @endforeach
                        </div>

                        <form method="GET" action="{{ route('suscripciones.index') }}" class="flex flex-col sm:flex-row gap-3 mb-4">
                            <input type="text" name="buscar" value="{{ $buscar }}" placeholder="Documento o nombre"
                                   class="px-3 py-2 border border-gray-300 rounded-md">
                            <select name="estado" class="px-3 py-2 border border-gray-300 rounded-md">
                                <option value="">Todos los estados</option>
                                @foreach($estados as $clave => $nombre)
                                    <option value="{{ $clave }}" {{ $estado === $clave ? 'selected' : '' }}>{{ $nombre }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="bg-black hover:bg-gray-700 text-white px-4 py-2 rounded">
                                <i class="fas fa-search mr-2"></i>Filtrar
                            </button>
                            <a href="{{ route('pagos.index') }}" class="bg-gray-500 hover:bg-gray-700 text-white hover:text-white px-4 py-2 rounded inline-flex items-center">
                                <i class="fas fa-receipt mr-2"></i>Pagos web
                            </a>
                            <a href="{{ route('suscripciones.auditoria') }}" class="bg-gray-500 hover:bg-gray-700 text-white hover:text-white px-4 py-2 rounded inline-flex items-center">
                                <i class="fas fa-clipboard-list mr-2"></i>Auditoría
                            </a>
                        </form>

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="bg-gray-50 text-left text-xs uppercase text-gray-600">
                                        <th class="px-3 py-2">#</th>
                                        <th class="px-3 py-2">Cliente</th>
                                        <th class="px-3 py-2">Plan</th>
                                        <th class="px-3 py-2">Estado</th>
                                        <th class="px-3 py-2">Mes</th>
                                        <th class="px-3 py-2">Próximo cobro</th>
                                        <th class="px-3 py-2">Tarjeta</th>
                                        <th class="px-3 py-2"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($suscripciones as $s)
                                        <tr>
                                            <td class="px-3 py-2">{{ $s->id }}</td>
                                            <td class="px-3 py-2">
                                                {{ optional($s->persona)->nombre_completo }}<br>
                                                <span class="text-xs text-gray-500">{{ optional($s->persona)->documento }}</span>
                                            </td>
                                            <td class="px-3 py-2">{{ optional($s->plan)->nombre_plan }}</td>
                                            <td class="px-3 py-2">
                                                <span class="px-2 py-1 rounded text-xs {{ $colores[$s->estado] ?? '' }}">{{ $estados[$s->estado] ?? $s->estado }}</span>
                                            </td>
                                            <td class="px-3 py-2">{{ $s->ciclo_actual }}{{ $s->duracion_meses ? ' de '.$s->duracion_meses : '' }}</td>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ $s->proximo_cobro ? $s->proximo_cobro->toDateString() : '—' }}</td>
                                            <td class="px-3 py-2">{{ $s->token ? $s->token->descripcion.($s->token->estaActivo() ? '' : ' (eliminada)') : '—' }}</td>
                                            <td class="px-3 py-2">
                                                <a href="{{ route('suscripciones.show', $s) }}" class="text-blue-600 hover:text-blue-800">
                                                    <i class="fas fa-eye mr-1"></i>Ver
                                                </a>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="8" class="px-3 py-6 text-center text-gray-500">No hay suscripciones para mostrar.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-4">{{ $suscripciones->links() }}</div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
