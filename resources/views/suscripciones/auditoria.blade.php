<x-app-layout>
    @php
        $etiquetas = [
            'valor_original' => 'valor original', 'valor_anterior' => 'valor anterior', 'valor_nuevo' => 'valor nuevo',
            'proximo_intento' => 'próximo intento', 'proximo_cobro' => 'próximo cobro', 'per_plan_id' => 'plan asignado',
            'cobro_id' => 'cobro', 'orden_id' => 'orden', 'nuevo_desde' => 'nuevo inicio', 'nuevo_hasta' => 'nuevo fin',
            'periodo_desde' => 'inicio original', 'periodo_hasta' => 'fin original', 'mensualidad_sin_pagar' => 'mensualidad sin pagar',
        ];
        $dinero = ['monto', 'valor_original', 'valor_anterior', 'valor_nuevo', 'descuento', 'multa', 'total_plan'];
        $pesos = function ($valor) { return '$'.number_format((float) $valor, 0, ',', '.'); };
    @endphp

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg">
                <section class="bg-white dark:bg-gray-900">
                    <div class="container px-6 py-7 mx-auto">
                        <div class="bg-slate-100/50 py-1 px-3 border-solid border-b rounded-lg mb-4">
                            <x-titulo titulo="Auditoría del débito automático"></x-titulo>
                        </div>

                        <p class="text-sm text-gray-500 mb-4">
                            Quién cobró, recibió pagos, aplicó descuentos, canceló o congeló, con fecha, hora e IP.
                            Los registros no se pueden editar ni borrar.
                        </p>

                        <form method="GET" action="{{ route('suscripciones.auditoria') }}" class="flex flex-col sm:flex-row flex-wrap gap-3 mb-4 items-end">
                            <div>
                                <label for="filtro_origen" class="block text-xs text-gray-500 mb-1">Quién</label>
                                <select name="origen" id="filtro_origen" class="px-3 py-2 border border-gray-300 rounded-md">
                                    @foreach($origenes as $clave => $nombre)
                                        <option value="{{ $clave }}" {{ $filtros['origen'] === $clave ? 'selected' : '' }}>{{ $nombre }}</option>
                                    @endforeach
                                    <option value="todos" {{ $filtros['origen'] === 'todos' ? 'selected' : '' }}>Todos</option>
                                </select>
                            </div>
                            <div>
                                <label for="filtro_usuario" class="block text-xs text-gray-500 mb-1">Usuario</label>
                                <select name="usuario" id="filtro_usuario" class="px-3 py-2 border border-gray-300 rounded-md">
                                    <option value="">Todos los usuarios</option>
                                    @foreach($usuarios as $u)
                                        <option value="{{ $u->id }}" {{ $filtros['usuario'] === $u->id ? 'selected' : '' }}>{{ $u->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="filtro_evento" class="block text-xs text-gray-500 mb-1">Acción</label>
                                <select name="evento" id="filtro_evento" class="px-3 py-2 border border-gray-300 rounded-md">
                                    <option value="">Todas las acciones</option>
                                    @foreach($eventos as $clave => $nombre)
                                        <option value="{{ $clave }}" {{ $filtros['evento'] === $clave ? 'selected' : '' }}>{{ $nombre }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="filtro_desde" class="block text-xs text-gray-500 mb-1">Desde</label>
                                <input type="date" name="desde" id="filtro_desde" value="{{ $filtros['desde'] }}" class="px-3 py-2 border border-gray-300 rounded-md">
                            </div>
                            <div>
                                <label for="filtro_hasta" class="block text-xs text-gray-500 mb-1">Hasta</label>
                                <input type="date" name="hasta" id="filtro_hasta" value="{{ $filtros['hasta'] }}" class="px-3 py-2 border border-gray-300 rounded-md">
                            </div>
                            @if($filtros['suscripcion'])
                                <input type="hidden" name="suscripcion" value="{{ $filtros['suscripcion'] }}">
                            @endif
                            <button type="submit" class="bg-black hover:bg-gray-700 text-white px-4 py-2 rounded">
                                <i class="fas fa-search mr-2"></i>Filtrar
                            </button>
                            <a href="{{ route('suscripciones.index') }}" class="bg-gray-500 hover:bg-gray-700 text-white hover:text-white px-4 py-2 rounded inline-flex items-center">
                                <i class="fas fa-sync-alt mr-2"></i>Débito automático
                            </a>
                        </form>

                        @if($filtros['suscripcion'])
                            <div class="bg-gray-100 text-gray-800 px-4 py-2 rounded mb-4 text-sm">
                                Solo el débito #{{ $filtros['suscripcion'] }}.
                                <a class="text-blue-600" href="{{ route('suscripciones.auditoria') }}">Ver todos</a>
                            </div>
                        @endif

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="bg-gray-50 text-left text-xs uppercase text-gray-600">
                                        <th class="px-3 py-2">Fecha</th>
                                        <th class="px-3 py-2">Quién</th>
                                        <th class="px-3 py-2">Acción</th>
                                        <th class="px-3 py-2">Cliente</th>
                                        <th class="px-3 py-2">Cambio</th>
                                        <th class="px-3 py-2">Detalle</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($registros as $a)
                                        @php $s = $a->suscripcion_ref ? $suscripciones->get($a->suscripcion_ref) : null; @endphp
                                        <tr>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ optional($a->created_at)->format('Y-m-d H:i:s') }}</td>
                                            <td class="px-3 py-2">
                                                @if($a->origen === 'admin' && $a->usuario)
                                                    <b>{{ $a->usuario->name }}</b><br>
                                                    <span class="text-xs text-gray-500">{{ $a->usuario->email }}{{ $a->ip ? ' · '.$a->ip : '' }}</span>
                                                @else
                                                    {{ $origenes[$a->origen] ?? $a->origen }}
                                                @endif
                                            </td>
                                            <td class="px-3 py-2">
                                                {{ $eventos[$a->evento] ?? str_replace('_', ' ', $a->evento) }}<br>
                                                <span class="text-xs text-gray-500">{{ $a->entidad_tipo }} #{{ $a->entidad_id }}</span>
                                            </td>
                                            <td class="px-3 py-2">
                                                @if($s)
                                                    {{ optional($s->persona)->nombre_completo }}<br>
                                                    <span class="text-xs text-gray-500">{{ optional($s->persona)->documento }} ·</span>
                                                    <a class="text-xs text-blue-600" href="{{ route('suscripciones.show', $s) }}">débito #{{ $s->id }}</a>
                                                @else
                                                    —
                                                @endif
                                            </td>
                                            <td class="px-3 py-2 text-xs">{{ $a->estado_anterior }}{{ $a->estado_nuevo ? ' → '.$a->estado_nuevo : '' }}</td>
                                            <td class="px-3 py-2 text-xs">
                                                @foreach((array) $a->detalle as $clave => $valor)
                                                    @if(! is_array($valor) && $valor !== null && $valor !== '')
                                                        <b>{{ $etiquetas[$clave] ?? str_replace('_', ' ', $clave) }}:</b>
                                                        {{ is_bool($valor) ? ($valor ? 'sí' : 'no') : (in_array($clave, $dinero, true) ? $pesos($valor) : $valor) }}
                                                    @endif
                                                @endforeach
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" class="px-3 py-6 text-center text-gray-500">No hay registros con esos filtros.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-4">{{ $registros->links() }}</div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
