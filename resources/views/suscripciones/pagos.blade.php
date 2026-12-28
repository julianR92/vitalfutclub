<x-app-layout>
    @php
        $pesos = function ($valor) { return '$'.number_format((float) $valor, 0, ',', '.'); };
        $colores = [
            'aprobada' => 'bg-green-100 text-green-800',
            'rechazada' => 'bg-red-100 text-red-800',
            'error' => 'bg-red-100 text-red-800',
            'expirada' => 'bg-gray-100 text-gray-800',
            'pendiente' => 'bg-yellow-100 text-yellow-800',
            'procesando' => 'bg-yellow-100 text-yellow-800',
            'creada' => 'bg-gray-100 text-gray-800',
        ];
    @endphp

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg">
                <section class="bg-white dark:bg-gray-900">
                    <div class="container px-6 py-7 mx-auto">
                        <div class="bg-slate-100/50 py-1 px-3 border-solid border-b rounded-lg mb-4">
                            <x-titulo titulo="Pagos iniciados en la web"></x-titulo>
                        </div>

                        <form method="GET" action="{{ route('pagos.index') }}" class="flex flex-col sm:flex-row gap-3 mb-4">
                            <input type="text" name="buscar" value="{{ $buscar }}" placeholder="Documento o referencia"
                                   class="px-3 py-2 border border-gray-300 rounded-md">
                            <select name="estado" class="px-3 py-2 border border-gray-300 rounded-md">
                                <option value="">Todos los estados</option>
                                @foreach($estados as $clave)
                                    <option value="{{ $clave }}" {{ $estado === $clave ? 'selected' : '' }}>{{ ucfirst($clave) }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="bg-black hover:bg-gray-700 text-white px-4 py-2 rounded">
                                <i class="fas fa-search mr-2"></i>Filtrar
                            </button>
                            <a href="{{ route('suscripciones.index') }}" class="bg-gray-500 hover:bg-gray-700 text-white hover:text-white px-4 py-2 rounded inline-flex items-center">
                                <i class="fas fa-sync-alt mr-2"></i>Débito automático
                            </a>
                        </form>

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="bg-gray-50 text-left text-xs uppercase text-gray-600">
                                        <th class="px-3 py-2">Fecha</th>
                                        <th class="px-3 py-2">Referencia</th>
                                        <th class="px-3 py-2">Documento</th>
                                        <th class="px-3 py-2">Plan</th>
                                        <th class="px-3 py-2">Tipo</th>
                                        <th class="px-3 py-2">Valor</th>
                                        <th class="px-3 py-2">Autorización / CUS</th>
                                        <th class="px-3 py-2">Estado</th>
                                        <th class="px-3 py-2">Detalle</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($ordenes as $orden)
                                        <tr>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ optional($orden->created_at)->format('Y-m-d H:i') }}</td>
                                            <td class="px-3 py-2 text-xs">{{ $orden->referencia }}<br><span class="text-gray-500">{{ $orden->request_id ? 'requestId '.$orden->request_id : '' }}</span></td>
                                            <td class="px-3 py-2">
                                                {{ $orden->documento }}
                                                @if($orden->persona)<br><span class="text-xs text-gray-500">{{ $orden->persona->nombre_completo }}</span>@endif
                                            </td>
                                            <td class="px-3 py-2">{{ optional($orden->plan)->nombre_plan }}</td>
                                            <td class="px-3 py-2">{{ $orden->tipo === 'suscripcion' ? 'Débito automático' : 'Pago único' }}</td>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ $orden->moneda ?: 'COP' }} {{ $pesos($orden->monto_total) }}</td>
                                            <td class="px-3 py-2">{{ optional($orden->transacciones->where('estado', 'aprobado')->whereIn('operacion', ['sesion_pago', 'collect'])->first())->autorizacion ?: '—' }}</td>
                                            <td class="px-3 py-2"><span class="px-2 py-1 rounded text-xs {{ $colores[$orden->estado] ?? '' }}">{{ $orden->estado }}</span></td>
                                            <td class="px-3 py-2 text-xs">
                                                {{ $orden->mensaje }}
                                                @if($orden->suscripcion_id)
                                                    <br><a class="text-blue-600" href="{{ route('suscripciones.show', $orden->suscripcion_id) }}">Ver débito #{{ $orden->suscripcion_id }}</a>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="9" class="px-3 py-6 text-center text-gray-500">No hay pagos para mostrar.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-4">{{ $ordenes->links() }}</div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
