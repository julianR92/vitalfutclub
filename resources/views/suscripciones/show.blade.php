<x-app-layout>
    @php
        $pesos = function ($valor) { return '$'.number_format((float) $valor, 0, ',', '.'); };
        $colorCobro = [
            'programado' => 'bg-gray-100 text-gray-800',
            'en_proceso' => 'bg-yellow-100 text-yellow-800',
            'aprobado' => 'bg-green-100 text-green-800',
            'fallido' => 'bg-red-100 text-red-800',
            'cancelado' => 'bg-gray-100 text-gray-800',
        ];
        $colorTransaccion = [
            'aprobado' => 'bg-green-100 text-green-800',
            'rechazado' => 'bg-red-100 text-red-800',
            'error' => 'bg-red-100 text-red-800',
            'pendiente' => 'bg-yellow-100 text-yellow-800',
        ];
        $operaciones = [
            'sesion_pago' => 'Pago en pasarela', 'sesion_token' => 'Inscripción de tarjeta',
            'collect' => 'Cobro con tarjeta inscrita', 'invalidate' => 'Baja de tarjeta', 'reverse' => 'Reverso',
        ];
        $nombreEstadoCobro = [
            'programado' => 'programado', 'en_proceso' => 'en proceso', 'aprobado' => 'pagado',
            'fallido' => 'rechazado · sin más intentos', 'cancelado' => 'anulado',
        ];
        $nombreCobro = function ($cobro) {
            return ucfirst($cobro->concepto).' '.$cobro->numero_ciclo;
        };
        // Mensualidad rechazada que sigue en reintento: el plan está suspendido.
        $enMora = $cobros->first(function ($cobro) {
            return $cobro->esMensualidad() && $cobro->estaPendiente() && $cobro->intentos > 0;
        });
        $maximoIntentos = (int) config('pagos.reintentos_max', 3);
        // Rechazo definitivo (intentos agotados o tarjeta que no admite reintento).
        $cobroFallido = $cobros->first(function ($cobro) {
            return $cobro->estado === 'fallido';
        });
        $bajaPorRechazo = in_array($suscripcion->motivo_baja, [\App\Models\Suscripcion::BAJA_MORA, \App\Models\Suscripcion::BAJA_TARJETA], true);
    @endphp

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg">
                <section class="bg-white dark:bg-gray-900">
                    <div class="container px-6 py-7 mx-auto">
                        <div class="bg-slate-100/50 py-1 px-3 border-solid border-b rounded-lg mb-4">
                            <x-titulo titulo="Débito automático #{{ $suscripcion->id }}"></x-titulo>
                        </div>

                        <div class="mb-4">
                            <a href="{{ route('suscripciones.index') }}" class="bg-gray-500 hover:bg-gray-700 text-white hover:text-white px-4 py-2 rounded inline-flex items-center">
                                <i class="fas fa-arrow-left mr-2"></i>Volver
                            </a>
                            <a href="{{ route('suscripciones.auditoria', ['suscripcion' => $suscripcion->id, 'origen' => 'todos']) }}" class="bg-gray-500 hover:bg-gray-700 text-white hover:text-white px-4 py-2 rounded inline-flex items-center">
                                <i class="fas fa-clipboard-list mr-2"></i>Auditoría completa
                            </a>
                        </div>

                        @if($enMora && $suscripcion->esVigente())
                            <div class="bg-yellow-100 text-yellow-800 px-4 py-2 rounded mb-4">
                                <b>Plan suspendido por falta de pago.</b>
                                La {{ mb_strtolower($nombreCobro($enMora)) }} del {{ $enMora->fecha_programada->toDateString() }} fue rechazada
                                (intento {{ $enMora->intentos }} de {{ $maximoIntentos }}) y el cliente no puede ingresar a clases.
                                @if($enMora->proximo_intento)
                                    Próximo intento automático: <b>{{ $enMora->proximo_intento->toDateString() }}</b>.
                                @endif
                                Mientras queden intentos puedes cobrarla desde aquí o recibir el pago en sede.
                                <b>Si el intento {{ $maximoIntentos }} se rechaza, el débito se da de baja y la tarjeta se elimina.</b>
                            </div>
                        @endif

                        @if($bajaPorRechazo && $cobroFallido)
                            <div class="bg-red-100 text-red-800 px-4 py-2 rounded mb-4">
                                <b>{{ $suscripcion->estado === 'cancelada' ? 'Débito dado de baja' : 'Débito sin tarjeta' }}: {{ mb_strtolower($suscripcion->nombreMotivoBaja()) }}.</b>
                                El cobro de {{ mb_strtolower($nombreCobro($cobroFallido)) }} fue rechazado{{ $cobroFallido->mensaje ? ' ('.rtrim($cobroFallido->mensaje, '.').')' : '' }}
                                y la tarjeta se eliminó en la pasarela; no se harán más cobros.
                                @if($suscripcion->estado === 'cancelada')
                                    Para volver, el cliente se inscribe de nuevo por la web.
                                @elseif($suscripcion->fecha_fin)
                                    El plan sigue hasta el {{ $suscripcion->fecha_fin->toDateString() }}.
                                @endif
                            </div>
                        @endif

                        @if(session('success'))
                            <div class="bg-green-100 text-green-800 px-4 py-2 rounded mb-4">{{ session('success') }}</div>
                        @endif
                        @if(session('error'))
                            <div class="bg-red-100 text-red-800 px-4 py-2 rounded mb-4">{{ session('error') }}</div>
                        @endif
                        @if($errors->any())
                            <div class="bg-red-100 text-red-800 px-4 py-2 rounded mb-4">
                                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                            </div>
                        @endif

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                            <div class="border border-gray-200 rounded-lg p-4 text-sm space-y-1">
                                <h3 class="text-base font-semibold text-gray-800 mb-2">Cliente y plan</h3>
                                <p><b>Cliente:</b>
                                    @if($suscripcion->persona)
                                        <a class="text-blue-600" href="{{ route('persona.detalle', ['persona' => $suscripcion->persona_id]) }}">{{ $suscripcion->persona->nombre_completo }}</a>
                                        ({{ $suscripcion->persona->documento }})
                                    @endif
                                </p>
                                <p><b>Plan:</b> {{ optional($suscripcion->plan)->nombre_plan }}</p>
                                <p><b>Sede:</b> {{ optional($suscripcion->sede)->nombre_sede ?? '—' }}</p>
                                <p><b>Estado:</b> {{ $estados[$suscripcion->estado] ?? $suscripcion->estado }}
                                    @if($suscripcion->motivo_baja) (motivo: {{ mb_strtolower($suscripcion->nombreMotivoBaja()) }}) @endif
                                </p>
                                <p><b>Inicio:</b> {{ $suscripcion->fecha_inicio->toDateString() }} · <b>Día de cobro:</b> {{ $suscripcion->dia_cobro }}</p>
                                <p><b>Meses pagados:</b> {{ $suscripcion->ciclo_actual }}{{ $suscripcion->duracion_meses ? ' de '.$suscripcion->duracion_meses : ' (sin fecha de terminación)' }}</p>
                                <p><b>Próximo cobro:</b> {{ $suscripcion->proximo_cobro ? $suscripcion->proximo_cobro->toDateString() : 'No hay más cobros' }}</p>
                                @if($suscripcion->fecha_fin)
                                    <p><b>Servicio hasta:</b> {{ $suscripcion->fecha_fin->toDateString() }}</p>
                                @endif
                                <p><b>Permanencia hasta:</b> {{ $suscripcion->permanencia_hasta ? $suscripcion->permanencia_hasta->toDateString() : 'Sin permanencia' }}</p>
                                <p><b>Tarjeta:</b>
                                    {{ $suscripcion->token ? $suscripcion->token->descripcion : '—' }}
                                    @if($suscripcion->token && ! $suscripcion->token->estaActivo())
                                        <span class="text-red-500">(dada de baja {{ optional($suscripcion->token->invalidado_at)->toDateString() }})</span>
                                    @endif
                                </p>
                                <p><b>Seguro:</b> {{ $suscripcion->seguro_incluido ? $pesos($suscripcion->seguro_valor).' a los '.$suscripcion->seguro_dias_cobro.' días' : 'No incluido' }}</p>
                                @if($suscripcion->observacion)
                                    <p><b>Observación:</b> {{ $suscripcion->observacion }}</p>
                                @endif
                            </div>

                            <div class="border border-gray-200 rounded-lg p-4 text-sm">
                                <h3 class="text-base font-semibold text-gray-800 mb-2">Cancelar débito automático</h3>
                                @if($cancelable)
                                    <form method="POST" action="{{ route('suscripciones.cancelar', $suscripcion) }}" class="space-y-4" id="form-cancelar-debito">
                                        @csrf
                                        <div>
                                            <label class="block mb-2">
                                                <input type="radio" name="modo" value="preaviso" checked>
                                                Con preaviso de {{ $conPreaviso['preaviso_dias'] }} días: efectiva el <b>{{ $conPreaviso['fecha_efectiva']->toDateString() }}</b>.
                                                Se cobran las mensualidades anteriores a esa fecha.
                                                @if($conPreaviso['multa'] > 0) Multa: <b>{{ $pesos($conPreaviso['multa']) }}</b>. @endif
                                            </label>
                                            <label class="block mb-2">
                                                <input type="radio" name="modo" value="sin_preaviso">
                                                Sin preaviso: no se cobra más y entrena hasta el fin del periodo pagado.
                                                @if($sinPreaviso['multa'] > 0) Multa: <b>{{ $pesos($sinPreaviso['multa']) }}</b>. @endif
                                            </label>
                                            <label class="block mb-2">
                                                <input type="radio" name="modo" value="inmediata">
                                                Baja inmediata: corta el servicio hoy y elimina la tarjeta.
                                            </label>
                                            @if($conPreaviso['dentro_de_permanencia'])
                                                <p class="text-xs text-gray-500">El cliente está dentro de la permanencia mínima (hasta {{ $conPreaviso['permanencia_hasta']->toDateString() }}).</p>
                                            @endif
                                        </div>
                                        <div>
                                            <label for="observacion" class="block text-sm font-medium text-gray-700 mb-2">Motivo *</label>
                                            <input type="text" name="observacion" id="observacion" maxlength="255" required
                                                   class="w-full px-3 py-2 border border-gray-300 rounded-md" value="{{ old('observacion') }}">
                                        </div>
                                        <button type="submit" class="bg-black hover:bg-gray-700 text-white px-4 py-2 rounded">
                                            <i class="fas fa-ban mr-2"></i>Cancelar débito
                                        </button>
                                    </form>
                                @else
                                    <p class="text-gray-500">Esta suscripción ya no admite cancelación.</p>
                                    @if($suscripcion->cancelacion_solicitada_at)
                                        <p class="mt-2">Solicitada el {{ $suscripcion->cancelacion_solicitada_at->toDateString() }},
                                            efectiva el {{ optional($suscripcion->cancelacion_efectiva)->toDateString() }}.
                                            Multa: {{ $pesos($suscripcion->cancelacion_multa) }}.</p>
                                    @endif
                                @endif
                            </div>
                        </div>

                        @if($cobrables->isNotEmpty() || $descontable)
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                                @if($cobrables->isNotEmpty())
                                    <div class="border border-gray-200 rounded-lg p-4 text-sm">
                                        <h3 class="text-base font-semibold text-gray-800 mb-2">Recibir pago por otro medio</h3>
                                        <p class="text-xs text-gray-500 mb-2">
                                            Para cuando el cliente paga en la sede (efectivo, transferencia, datáfono). El cobro queda pagado
                                            <b>sin hacer ningún cargo a la tarjeta</b>, el plan se activa y se pasa a la siguiente cuota.
                                        </p>
                                        <form method="POST" action="{{ route('suscripciones.pagos-en-sede', $suscripcion) }}" class="space-y-3" id="form-pago-sede">
                                            @csrf
                                            <div>
                                                <label for="pago_cobro_id" class="block text-sm font-medium text-gray-700 mb-2">Cobro que se paga *</label>
                                                <select name="cobro_id" id="pago_cobro_id" required class="w-full px-3 py-2 border border-gray-300 rounded-md">
                                                    @foreach($cobrables as $cobro)
                                                        <option value="{{ $cobro->id }}" data-nombre="{{ $nombreCobro($cobro) }}" data-concepto="{{ $cobro->concepto }}" data-monto="{{ $cobro->monto }}"
                                                                {{ (int) old('cobro_id') === $cobro->id ? 'selected' : '' }}>
                                                            {{ $nombreCobro($cobro) }} — {{ $pesos($cobro->monto) }} (del {{ $cobro->fecha_programada->toDateString() }})
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <label for="pago_medio" class="block text-sm font-medium text-gray-700 mb-2">Medio de pago *</label>
                                                <select name="medio" id="pago_medio" required class="w-full px-3 py-2 border border-gray-300 rounded-md">
                                                    @foreach($medios as $clave => $nombre)
                                                        <option value="{{ $clave }}" {{ old('medio') === $clave ? 'selected' : '' }}>{{ $nombre }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <label for="pago_referencia" class="block text-sm font-medium text-gray-700 mb-2">N.º de recibo o comprobante</label>
                                                <input type="text" name="referencia" id="pago_referencia" maxlength="60"
                                                       class="w-full px-3 py-2 border border-gray-300 rounded-md" value="{{ old('referencia') }}">
                                            </div>
                                            <div>
                                                <label for="pago_observacion" class="block text-sm font-medium text-gray-700 mb-2">Observación</label>
                                                <input type="text" name="observacion" id="pago_observacion" maxlength="255"
                                                       class="w-full px-3 py-2 border border-gray-300 rounded-md" value="{{ old('observacion') }}">
                                            </div>
                                            <button type="submit" class="bg-black hover:bg-gray-700 text-white px-4 py-2 rounded">
                                                <i class="fas fa-hand-holding-usd mr-2"></i>Registrar pago recibido
                                            </button>
                                        </form>
                                    </div>
                                @endif

                                @if($descontable)
                                    <div class="border border-gray-200 rounded-lg p-4 text-sm">
                                        <h3 class="text-base font-semibold text-gray-800 mb-2">Descuento a la mensualidad pendiente</h3>
                                        <p class="mb-2">
                                            <b>{{ $nombreCobro($descontable) }}</b> del {{ $descontable->fecha_programada->toDateString() }}:
                                            @if($descontable->tieneDescuento())
                                                <span class="text-gray-500" style="text-decoration: line-through;">{{ $pesos($descontable->monto_original) }}</span>
                                                <b>{{ $pesos($descontable->monto) }}</b>
                                                <span class="text-green-700">(descuento de {{ $pesos($descontable->monto_original - $descontable->monto) }})</span>
                                            @else
                                                <b>{{ $pesos($descontable->monto) }}</b>
                                            @endif
                                        </p>
                                        <p class="text-xs text-gray-500 mb-2">
                                            Solo cambia este cobro; el mes siguiente vuelve a su tarifa. Queda registrado quién lo aplicó y el motivo, y se avisa al cliente por correo.
                                        </p>
                                        <form method="POST" action="{{ route('suscripciones.cobros.descuento', $descontable) }}" class="space-y-3" id="form-descuento"
                                              data-original="{{ $descontable->valorSinDescuento() }}" data-actual="{{ $descontable->monto }}"
                                              data-minimo="{{ $cobroMinimo }}" data-nombre="{{ $nombreCobro($descontable) }}">
                                            @csrf
                                            <div>
                                                <label for="descuento_tipo" class="block text-sm font-medium text-gray-700 mb-2">Tipo de descuento *</label>
                                                <select name="tipo" id="descuento_tipo" required class="w-full px-3 py-2 border border-gray-300 rounded-md">
                                                    <option value="porcentaje" {{ old('tipo') === 'porcentaje' ? 'selected' : '' }}>Porcentaje (%)</option>
                                                    <option value="valor" {{ old('tipo') === 'valor' ? 'selected' : '' }}>Valor en pesos ($)</option>
                                                    @if($descontable->tieneDescuento())
                                                        <option value="quitar" {{ old('tipo') === 'quitar' ? 'selected' : '' }}>Quitar el descuento</option>
                                                    @endif
                                                </select>
                                            </div>
                                            <div>
                                                {{-- En pesos se muestra como "$ 10.000" y así llega al servidor, que lo convierte a entero. --}}
                                                <label for="descuento_cantidad" id="descuento_cantidad_etiqueta" class="block text-sm font-medium text-gray-700 mb-2">Descuento</label>
                                                <input type="text" name="cantidad" id="descuento_cantidad" inputmode="numeric" autocomplete="off"
                                                       class="w-full px-3 py-2 border border-gray-300 rounded-md" value="{{ old('cantidad') }}">
                                                <p class="text-xs text-gray-500" id="descuento_vista_previa"></p>
                                            </div>
                                            <div>
                                                <label for="descuento_motivo" class="block text-sm font-medium text-gray-700 mb-2">Motivo (promoción, convenio…)</label>
                                                <input type="text" name="motivo" id="descuento_motivo" maxlength="255"
                                                       class="w-full px-3 py-2 border border-gray-300 rounded-md" value="{{ old('motivo') }}">
                                            </div>
                                            <button type="submit" class="bg-black hover:bg-gray-700 text-white px-4 py-2 rounded">
                                                <i class="fas fa-tag mr-2"></i>Aplicar descuento
                                            </button>
                                        </form>
                                    </div>
                                @endif
                            </div>
                        @endif

                        <h3 class="text-base font-semibold text-gray-800 mb-2">Cobros</h3>
                        <div class="overflow-x-auto mb-6">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="bg-gray-50 text-left text-xs uppercase text-gray-600">
                                        <th class="px-3 py-2">Concepto</th>
                                        <th class="px-3 py-2">Periodo</th>
                                        <th class="px-3 py-2">Valor</th>
                                        <th class="px-3 py-2">Programado</th>
                                        <th class="px-3 py-2">Estado</th>
                                        <th class="px-3 py-2">Intentos</th>
                                        {{-- Antes de "Detalle" (la columna más ancha) para que el botón no quede fuera de pantalla. --}}
                                        <th class="px-3 py-2">Cobrar con tarjeta</th>
                                        <th class="px-3 py-2">Detalle</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($cobros as $cobro)
                                        <tr>
                                            <td class="px-3 py-2">{{ ucfirst($cobro->concepto) }} {{ $cobro->numero_ciclo }}</td>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ optional($cobro->periodo_desde)->toDateString() }} → {{ optional($cobro->periodo_hasta)->toDateString() }}</td>
                                            <td class="px-3 py-2 whitespace-nowrap">
                                                @if($cobro->tieneDescuento())
                                                    <span class="text-gray-500" style="text-decoration: line-through;">{{ $pesos($cobro->monto_original) }}</span>
                                                    <b>{{ $pesos($cobro->monto) }}</b>
                                                @else
                                                    {{ $pesos($cobro->monto) }}
                                                @endif
                                            </td>
                                            <td class="px-3 py-2 whitespace-nowrap">
                                                {{ $cobro->fecha_programada->toDateString() }}
                                                @if($cobro->proximo_intento)<br><span class="text-xs text-gray-500">Reintento: {{ $cobro->proximo_intento->toDateString() }}</span>@endif
                                            </td>
                                            <td class="px-3 py-2"><span class="px-2 py-1 rounded text-xs {{ $colorCobro[$cobro->estado] ?? '' }}">{{ $nombreEstadoCobro[$cobro->estado] ?? $cobro->estado }}</span></td>
                                            <td class="px-3 py-2">{{ $cobro->intentos }}</td>
                                            <td class="px-3 py-2">
                                                {{-- Cobro vencido y sin pagar (mensualidad, seguro o multa): se puede cobrar ya. --}}
                                                @if($cobrables->contains('id', $cobro->id))
                                                    @if($tarjetaActiva)
                                                        <form method="POST" action="{{ route('suscripciones.cobros.reintentar', $cobro) }}" data-cobrar-ahora
                                                              data-concepto="{{ $cobro->concepto }}" data-numero="{{ $cobro->numero_ciclo }}"
                                                              data-monto="{{ $cobro->monto }}" data-intentos="{{ $cobro->intentos }}">
                                                            <p class="text-xs text-gray-500 mb-1">Intento {{ $cobro->intentos + 1 }} de {{ $maximoIntentos }}</p>
                                                            @csrf
                                                            {{-- El envío lo intercepta la confirmación (script al final de la vista). --}}
                                                            <button type="submit" title="Cobrar con la tarjeta inscrita; pide confirmación antes de cobrar"
                                                                    class="inline-flex items-center bg-black hover:bg-gray-700 text-white text-xs font-semibold px-3 py-2 rounded shadow-sm whitespace-nowrap transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500 disabled:opacity-50 disabled:cursor-not-allowed">
                                                                <i class="fas fa-credit-card mr-2"></i>{{ $cobro->intentos > 0 ? 'Reintentar cobro' : 'Cobrar ahora' }}
                                                            </button>
                                                        </form>
                                                    @else
                                                        <span class="text-xs text-gray-500">Tarjeta no activa: recibe el pago por otro medio</span>
                                                    @endif
                                                @endif
                                            </td>
                                            <td class="px-3 py-2 text-xs">
                                                {{ $cobro->mensaje }}
                                                @if($cobro->estado === 'fallido')
                                                    <br><b>Tarjeta eliminada.</b>
                                                    @if($suscripcion->motivo_baja) {{ $suscripcion->estado === 'cancelada' ? 'Débito dado de baja' : 'Sin más cobros' }}: {{ mb_strtolower($suscripcion->nombreMotivoBaja()) }}. @endif
                                                @endif
                                                @if($cobro->estado === 'aprobado' && $cobro->medio_pago)
                                                    <b>{{ $cobro->esPagoManual() ? 'Pago en sede:' : 'Pagado con:' }}</b> {{ $cobro->nombreMedioPago() }}
                                                    @if($cobro->pago_referencia) · Recibo {{ $cobro->pago_referencia }} @endif
                                                    @if($cobro->pago_observacion) · {{ $cobro->pago_observacion }} @endif
                                                    @if($cobro->pagoRegistradoPor) · Registró {{ $cobro->pagoRegistradoPor->name }} @endif
                                                @endif
                                                @if($cobro->tieneDescuento())
                                                    <br><span class="text-green-700"><b>Descuento:</b> {{ $cobro->descuento_motivo }}
                                                        @if($cobro->descuentoPor) ({{ $cobro->descuentoPor->name }}, {{ optional($cobro->descuento_at)->format('Y-m-d') }}) @endif
                                                    </span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="8" class="px-3 py-6 text-center text-gray-500">Sin cobros.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <h3 class="text-base font-semibold text-gray-800 mb-2">Operaciones con la pasarela</h3>
                        <div class="overflow-x-auto mb-6">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="bg-gray-50 text-left text-xs uppercase text-gray-600">
                                        <th class="px-3 py-2">Fecha</th>
                                        <th class="px-3 py-2">Operación</th>
                                        <th class="px-3 py-2">Referencia</th>
                                        <th class="px-3 py-2">Valor</th>
                                        <th class="px-3 py-2">Estado</th>
                                        <th class="px-3 py-2">Autorización</th>
                                        <th class="px-3 py-2">Respuesta</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($transacciones as $t)
                                        <tr>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ optional($t->created_at)->format('Y-m-d H:i') }}</td>
                                            <td class="px-3 py-2">{{ $operaciones[$t->operacion] ?? $t->operacion }}{{ $t->operacion === 'collect' ? ' (intento '.$t->intento.')' : '' }}</td>
                                            <td class="px-3 py-2 text-xs">{{ $t->referencia }}<br><span class="text-gray-500">{{ $t->request_id ? 'requestId '.$t->request_id : '' }}</span></td>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ $t->moneda ?: 'COP' }} {{ $pesos($t->monto) }}</td>
                                            <td class="px-3 py-2"><span class="px-2 py-1 rounded text-xs {{ $colorTransaccion[$t->estado] ?? 'bg-gray-100 text-gray-800' }}">{{ $t->estado }}</span></td>
                                            <td class="px-3 py-2">{{ $t->autorizacion }}</td>
                                            <td class="px-3 py-2 text-xs">{{ trim($t->razon.' '.$t->mensaje) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="7" class="px-3 py-6 text-center text-gray-500">Sin operaciones.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <h3 class="text-base font-semibold text-gray-800 mb-2">Auditoría</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="bg-gray-50 text-left text-xs uppercase text-gray-600">
                                        <th class="px-3 py-2">Fecha</th>
                                        <th class="px-3 py-2">Quién</th>
                                        <th class="px-3 py-2">Sobre</th>
                                        <th class="px-3 py-2">Evento</th>
                                        <th class="px-3 py-2">Cambio</th>
                                        <th class="px-3 py-2">Detalle</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($auditoria as $a)
                                        <tr>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ optional($a->created_at)->format('Y-m-d H:i:s') }}</td>
                                            <td class="px-3 py-2">
                                                @if($a->origen === 'admin' && $a->usuario)
                                                    <b>{{ $a->usuario->name }}</b><br><span class="text-xs text-gray-500">panel</span>
                                                @else
                                                    {{ $a->origen }}
                                                @endif
                                            </td>
                                            <td class="px-3 py-2">{{ $a->entidad_tipo }} #{{ $a->entidad_id }}</td>
                                            <td class="px-3 py-2">{{ $eventos[$a->evento] ?? str_replace('_', ' ', $a->evento) }}</td>
                                            <td class="px-3 py-2 text-xs">{{ $a->estado_anterior }}{{ $a->estado_nuevo ? ' → '.$a->estado_nuevo : '' }}</td>
                                            <td class="px-3 py-2 text-xs">
                                                @foreach((array) $a->detalle as $clave => $valor)
                                                    @if(! is_array($valor) && $valor !== null && $valor !== '')
                                                        <b>{{ $clave }}:</b> {{ is_bool($valor) ? ($valor ? 'sí' : 'no') : $valor }}
                                                    @endif
                                                @endforeach
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" class="px-3 py-6 text-center text-gray-500">Sin registros.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
    @if($cancelable)
        @php
            $mensualidadPendiente = $cobros->first(function ($cobro) {
                return $cobro->esMensualidad() && $cobro->estaPendiente();
            });

            $datosCancelacion = [
                'cliente' => optional($suscripcion->persona)->nombre_completo,
                'plan' => optional($suscripcion->plan)->nombre_plan,
                'tarjeta' => $suscripcion->token ? $suscripcion->token->descripcion : null,
                // Mensualidad rechazada sin pagar: el plan ya está suspendido.
                'enMora' => (bool) $enMora,
                'finPeriodo' => $suscripcion->proximo_cobro ? $suscripcion->proximo_cobro->toDateString() : optional($suscripcion->fecha_fin)->toDateString(),
                'pendiente' => $mensualidadPendiente ? [
                    'fecha' => $mensualidadPendiente->fecha_programada->toDateString(),
                    'monto' => $mensualidadPendiente->monto,
                ] : null,
                'preaviso' => [
                    'dias' => $conPreaviso['preaviso_dias'],
                    'efectiva' => $conPreaviso['fecha_efectiva']->toDateString(),
                    'multa' => $conPreaviso['multa'],
                    // La mensualidad pendiente se cobra si cae antes de la fecha efectiva.
                    'cobraPendiente' => $mensualidadPendiente
                        ? $mensualidadPendiente->fecha_programada->lt($conPreaviso['fecha_efectiva'])
                        : false,
                ],
                'sinPreaviso' => ['multa' => $sinPreaviso['multa']],
            ];
        @endphp

        @push('js')
        <script>
            (function () {
                var formulario = document.getElementById('form-cancelar-debito');
                if (!formulario) { return; }

                var datos = @json($datosCancelacion);

                function pesos(valor) {
                    return '$ ' + Number(valor || 0).toLocaleString('es-CO');
                }

                // Qué va a pasar según la opción elegida.
                function consecuencias(modo) {
                    var lista = [];

                    if (modo === 'inmediata') {
                        lista.push('El plan se desactiva hoy: el cliente ya no podrá ingresar a clases.');
                        lista.push('Se anulan los cobros pendientes y no se cobra nada más.');
                        lista.push('Se elimina la tarjeta inscrita' + (datos.tarjeta ? ' (' + datos.tarjeta + ').' : '.'));
                        lista.push('No se devuelve dinero del periodo ya pagado.');
                    } else if (modo === 'sin_preaviso') {
                        lista.push('No se cobra ninguna mensualidad más.');
                        if (datos.enMora) {
                            lista.push('Se anula la mensualidad que está sin pagar. El plan ya está suspendido, así que el débito termina.');
                        } else {
                            lista.push('El cliente sigue entrenando hasta el ' + (datos.finPeriodo || 'fin del periodo pagado') + '.');
                        }
                        if (datos.sinPreaviso.multa > 0) {
                            lista.push('Se cobra una multa de ' + pesos(datos.sinPreaviso.multa) + ' a la tarjeta inscrita.');
                        }
                        lista.push('La tarjeta inscrita se elimina cuando no queden cobros pendientes.');
                    } else {
                        lista.push('La cancelación queda efectiva el ' + datos.preaviso.efectiva + ' (preaviso de ' + datos.preaviso.dias + ' días).');
                        if (datos.pendiente && datos.preaviso.cobraPendiente && datos.enMora) {
                            lista.push('La mensualidad del ' + datos.pendiente.fecha + ' por ' + pesos(datos.pendiente.monto) + ' sigue en reintento: se puede cobrar o recibir en sede mientras queden intentos. Si se agotan, el débito se da de baja y la tarjeta se elimina.');
                        } else if (datos.pendiente && datos.preaviso.cobraPendiente) {
                            lista.push('Todavía se cobra la mensualidad del ' + datos.pendiente.fecha + ' por ' + pesos(datos.pendiente.monto) + ', y cualquier otra anterior a la fecha efectiva.');
                        } else {
                            lista.push('No queda ninguna mensualidad por cobrar antes de esa fecha.');
                        }
                        if (datos.preaviso.multa > 0) {
                            lista.push('Se cobra una multa de ' + pesos(datos.preaviso.multa) + ' a la tarjeta inscrita.');
                        }
                        lista.push(datos.enMora
                            ? 'El plan sigue suspendido mientras no se pague; la tarjeta se elimina cuando el débito termine o se agoten los intentos.'
                            : 'El cliente entrena hasta que termine el último periodo pagado; después se elimina la tarjeta.');
                    }

                    lista.push('Se envía un correo al cliente con el aviso.');

                    return lista;
                }

                var titulos = {
                    preaviso: '¿Cancelar con preaviso?',
                    sin_preaviso: '¿Cancelar sin preaviso?',
                    inmediata: '¿Dar de baja ahora?'
                };

                var botones = {
                    preaviso: 'Sí, cancelar con preaviso',
                    sin_preaviso: 'Sí, cancelar sin preaviso',
                    inmediata: 'Sí, dar de baja hoy'
                };

                // El contenido se arma con nodos de texto (no HTML) porque el
                // nombre del cliente y el motivo son texto escrito por personas.
                function contenido(modo, motivo) {
                    var caja = document.createElement('div');
                    caja.style.textAlign = 'left';
                    caja.style.fontSize = '15px';

                    var quien = document.createElement('p');
                    quien.style.marginBottom = '12px';
                    var negrita = document.createElement('b');
                    negrita.textContent = datos.cliente || 'Cliente';
                    quien.appendChild(negrita);
                    quien.appendChild(document.createTextNode(datos.plan ? ' · ' + datos.plan : ''));
                    caja.appendChild(quien);

                    var lista = document.createElement('ul');
                    lista.style.paddingLeft = '20px';
                    lista.style.listStyle = 'disc';
                    lista.style.marginBottom = '12px';
                    consecuencias(modo).forEach(function (texto) {
                        var item = document.createElement('li');
                        item.style.marginBottom = '6px';
                        item.textContent = texto;
                        lista.appendChild(item);
                    });
                    caja.appendChild(lista);

                    var razon = document.createElement('p');
                    razon.style.marginBottom = '12px';
                    var etiqueta = document.createElement('b');
                    etiqueta.textContent = 'Motivo: ';
                    razon.appendChild(etiqueta);
                    razon.appendChild(document.createTextNode(motivo));
                    caja.appendChild(razon);

                    var aviso = document.createElement('p');
                    aviso.style.color = '#b91c1c';
                    aviso.style.fontWeight = '600';
                    aviso.textContent = 'Esta acción no se puede deshacer.';
                    caja.appendChild(aviso);

                    return caja;
                }

                formulario.addEventListener('submit', function (evento) {
                    evento.preventDefault();

                    var elegido = formulario.querySelector('input[name="modo"]:checked');
                    var modo = elegido ? elegido.value : 'preaviso';
                    var campoMotivo = formulario.querySelector('[name="observacion"]');
                    var motivo = (campoMotivo.value || '').trim();

                    if (motivo.length < 5) {
                        if (window.Swal) {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Falta el motivo',
                                text: 'Escribe el motivo de la cancelación (mínimo 5 caracteres). Queda guardado en la auditoría.',
                                confirmButtonText: 'Entendido',
                                confirmButtonColor: '#111827'
                            }).then(function () { campoMotivo.focus(); });
                        } else {
                            alert('Escribe el motivo de la cancelación (mínimo 5 caracteres).');
                            campoMotivo.focus();
                        }
                        return;
                    }

                    // Sin la librería de alertas se conserva una confirmación básica.
                    if (!window.Swal) {
                        if (confirm(titulos[modo] + '\n\n' + consecuencias(modo).join('\n') + '\n\nEsta acción no se puede deshacer.')) {
                            formulario.submit();
                        }
                        return;
                    }

                    Swal.fire({
                        icon: 'warning',
                        title: titulos[modo],
                        html: contenido(modo, motivo),
                        showCancelButton: true,
                        focusCancel: true,
                        reverseButtons: true,
                        confirmButtonText: botones[modo],
                        cancelButtonText: 'No, volver',
                        confirmButtonColor: modo === 'inmediata' ? '#b91c1c' : '#111827',
                        cancelButtonColor: '#6b7280',
                        width: 560
                    }).then(function (resultado) {
                        if (resultado.isConfirmed) {
                            formulario.submit();
                        }
                    });
                });
            })();
        </script>
        @endpush
    @endif
    @php
        $contextoCobro = [
            'cliente' => optional($suscripcion->persona)->nombre_completo,
            'plan' => optional($suscripcion->plan)->nombre_plan,
            'tarjeta' => $suscripcion->token ? $suscripcion->token->descripcion : null,
            'maximo' => (int) config('pagos.reintentos_max', 3),
            'intervalo' => (int) config('pagos.reintento_intervalo_dias', 3),
        ];
    @endphp

    @push('js')
    <script>
        (function () {
            var formularios = document.querySelectorAll('form[data-cobrar-ahora]');
            if (!formularios.length) { return; }

            var contexto = @json($contextoCobro);

            var nombres = { mensualidad: 'la mensualidad', seguro: 'el seguro', multa: 'la multa de cancelación' };

            function pesos(valor) {
                return '$ ' + Number(valor || 0).toLocaleString('es-CO');
            }

            function consecuencias(cobro) {
                var intento = cobro.intentos + 1;
                var esUltimo = intento >= contexto.maximo;
                var esMensualidad = cobro.concepto === 'mensualidad';
                var lista = [];

                lista.push('Se cobra ahora ' + (nombres[cobro.concepto] || cobro.concepto)
                    + (cobro.concepto === 'multa' ? '' : ' ' + cobro.numero)
                    + ' por ' + pesos(cobro.monto)
                    + (contexto.tarjeta ? ' a la ' + contexto.tarjeta + '.' : ' a la tarjeta inscrita.'));
                lista.push('Es el intento ' + intento + ' de ' + contexto.maximo + (esUltimo ? ': el ÚLTIMO permitido.' : '.'));

                if (esMensualidad) {
                    lista.push('Si se aprueba, el plan queda activo y el cliente recibe la factura por correo.');
                    lista.push(esUltimo
                        ? 'Si la tarjeta lo rechaza, el débito se da de baja y la tarjeta se elimina: el cliente tendrá que inscribirse de nuevo por la web.'
                        : 'Si la tarjeta lo rechaza, el plan queda suspendido y se programa otro intento automático en ' + contexto.intervalo + ' días.');
                } else {
                    lista.push('Si se aprueba, el cliente recibe el aviso por correo.');
                    lista.push(esUltimo
                        ? 'Si la tarjeta lo rechaza, la tarjeta se elimina, no se cobra nada más y el plan termina al final del periodo ya pagado.'
                        : 'Si la tarjeta lo rechaza, se programa otro intento automático en ' + contexto.intervalo + ' días.');
                }

                lista.push('Si el banco indica que la tarjeta no se puede volver a cobrar (vencida, bloqueada, reportada), se elimina de inmediato aunque queden intentos.');

                if (esUltimo) {
                    lista.push('Si prefieres no arriesgar el último intento, recibe el pago en sede.');
                }

                return { lista: lista, esUltimo: esUltimo };
            }

            // Nodos de texto, no HTML: el nombre del cliente lo escribió una persona.
            function contenido(lista) {
                var caja = document.createElement('div');
                caja.style.textAlign = 'left';
                caja.style.fontSize = '15px';

                var quien = document.createElement('p');
                quien.style.marginBottom = '12px';
                var negrita = document.createElement('b');
                negrita.textContent = contexto.cliente || 'Cliente';
                quien.appendChild(negrita);
                quien.appendChild(document.createTextNode(contexto.plan ? ' · ' + contexto.plan : ''));
                caja.appendChild(quien);

                var ul = document.createElement('ul');
                ul.style.paddingLeft = '20px';
                ul.style.listStyle = 'disc';
                lista.forEach(function (texto) {
                    var item = document.createElement('li');
                    item.style.marginBottom = '6px';
                    item.textContent = texto;
                    ul.appendChild(item);
                });
                caja.appendChild(ul);

                return caja;
            }

            formularios.forEach(function (formulario) {
                var enviado = false;

                formulario.addEventListener('submit', function (evento) {
                    evento.preventDefault();

                    if (enviado) { return; } // evita un doble cobro por doble clic

                    var cobro = {
                        concepto: formulario.dataset.concepto,
                        numero: formulario.dataset.numero,
                        monto: parseInt(formulario.dataset.monto, 10) || 0,
                        intentos: parseInt(formulario.dataset.intentos, 10) || 0
                    };
                    var detalle = consecuencias(cobro);

                    function enviar() {
                        enviado = true;
                        var boton = formulario.querySelector('button[type="submit"]');
                        if (boton) { boton.disabled = true; }
                        formulario.submit();
                    }

                    // Sin la librería de alertas se conserva una confirmación básica.
                    if (!window.Swal) {
                        if (confirm('¿Cobrar ahora?\n\n' + detalle.lista.join('\n'))) { enviar(); }
                        return;
                    }

                    Swal.fire({
                        icon: detalle.esUltimo ? 'warning' : 'question',
                        title: '¿Cobrar ahora?',
                        html: contenido(detalle.lista),
                        showCancelButton: true,
                        focusCancel: true,
                        reverseButtons: true,
                        confirmButtonText: 'Sí, cobrar ' + pesos(cobro.monto),
                        cancelButtonText: 'No, volver',
                        confirmButtonColor: detalle.esUltimo ? '#b91c1c' : '#111827',
                        cancelButtonColor: '#6b7280',
                        width: 560
                    }).then(function (resultado) {
                        if (!resultado.isConfirmed) { return; }

                        // La respuesta de la pasarela puede tardar unos segundos.
                        Swal.fire({
                            title: 'Cobrando…',
                            text: 'Esperando la respuesta de la pasarela. No cierres esta página.',
                            allowOutsideClick: false,
                            allowEscapeKey: false,
                            showConfirmButton: false,
                            didOpen: function () { Swal.showLoading(); }
                        });

                        enviar();
                    });
                });
            });
        })();
    </script>
    @endpush

    {{-- Confirmación del pago recibido en sede y del descuento. --}}
    @push('js')
    <script>
        (function () {
            var cliente = @json(optional($suscripcion->persona)->nombre_completo);
            var plan = @json(optional($suscripcion->plan)->nombre_plan);

            function pesos(valor) {
                return '$ ' + Number(valor || 0).toLocaleString('es-CO');
            }

            // Nodos de texto, no HTML: nombre, motivo y observación los escribe una persona.
            function contenido(lista) {
                var caja = document.createElement('div');
                caja.style.textAlign = 'left';
                caja.style.fontSize = '15px';

                var quien = document.createElement('p');
                quien.style.marginBottom = '12px';
                var negrita = document.createElement('b');
                negrita.textContent = cliente || 'Cliente';
                quien.appendChild(negrita);
                quien.appendChild(document.createTextNode(plan ? ' · ' + plan : ''));
                caja.appendChild(quien);

                var ul = document.createElement('ul');
                ul.style.paddingLeft = '20px';
                ul.style.listStyle = 'disc';
                lista.forEach(function (texto) {
                    var item = document.createElement('li');
                    item.style.marginBottom = '6px';
                    item.textContent = texto;
                    ul.appendChild(item);
                });
                caja.appendChild(ul);

                return caja;
            }

            function aviso(titulo, texto, campo) {
                if (window.Swal) {
                    Swal.fire({ icon: 'warning', title: titulo, text: texto, confirmButtonText: 'Entendido', confirmButtonColor: '#111827' })
                        .then(function () { if (campo) { campo.focus(); } });
                } else {
                    alert(texto);
                    if (campo) { campo.focus(); }
                }
            }

            // Pide confirmación y envía una sola vez (evita registrar dos veces por doble clic).
            function confirmar(formulario, titulo, lista, boton) {
                function enviar() {
                    var submit = formulario.querySelector('button[type="submit"]');
                    if (submit) { submit.disabled = true; }
                    formulario.dataset.enviado = '1';
                    formulario.submit();
                }

                if (!window.Swal) {
                    if (confirm(titulo + '\n\n' + lista.join('\n'))) { enviar(); }
                    return;
                }

                Swal.fire({
                    icon: 'question',
                    title: titulo,
                    html: contenido(lista),
                    showCancelButton: true,
                    focusCancel: true,
                    reverseButtons: true,
                    confirmButtonText: boton,
                    cancelButtonText: 'No, volver',
                    confirmButtonColor: '#111827',
                    cancelButtonColor: '#6b7280',
                    width: 560
                }).then(function (resultado) {
                    if (resultado.isConfirmed) { enviar(); }
                });
            }

            /* ---------- Pago recibido en sede ---------- */
            var pago = document.getElementById('form-pago-sede');

            if (pago) {
                pago.addEventListener('submit', function (evento) {
                    evento.preventDefault();
                    if (pago.dataset.enviado) { return; }

                    var cobro = pago.querySelector('[name="cobro_id"]').selectedOptions[0];
                    var medio = pago.querySelector('[name="medio"]');
                    var referencia = (pago.querySelector('[name="referencia"]').value || '').trim();
                    var observacion = pago.querySelector('[name="observacion"]');

                    if (medio.value === 'otro' && (observacion.value || '').trim() === '') {
                        aviso('Falta la observación', 'Con el medio "Otro" describe en la observación cómo se recibió el pago.', observacion);
                        return;
                    }

                    var monto = parseInt(cobro.dataset.monto, 10) || 0;
                    var lista = [
                        'Confirmas que YA recibiste ' + pesos(monto) + ' por ' + cobro.dataset.nombre.toLowerCase()
                            + ' (' + medio.selectedOptions[0].textContent.trim().toLowerCase() + (referencia ? ', recibo ' + referencia : '') + ').',
                        'No se hace ningún cargo a la tarjeta inscrita.'
                    ];

                    if (cobro.dataset.concepto === 'mensualidad') {
                        lista.push('El plan queda activo, se genera la factura y se envía al correo del cliente.');
                        lista.push('La siguiente mensualidad queda programada para cobrarse a la tarjeta en su fecha.');
                    } else {
                        lista.push('El cliente recibe el aviso del pago por correo.');
                    }

                    lista.push('Queda registrado a tu nombre en la auditoría. No se puede deshacer desde el panel.');

                    confirmar(pago, '¿Registrar el pago recibido?', lista, 'Sí, recibí ' + pesos(monto));
                });
            }

            /* ---------- Descuento ---------- */
            var descuento = document.getElementById('form-descuento');

            if (descuento) {
                var original = parseInt(descuento.dataset.original, 10) || 0;
                var actual = parseInt(descuento.dataset.actual, 10) || 0;
                var minimo = parseInt(descuento.dataset.minimo, 10) || 0;
                var tipo = descuento.querySelector('[name="tipo"]');
                var cantidad = descuento.querySelector('[name="cantidad"]');
                var motivo = descuento.querySelector('[name="motivo"]');
                var vista = document.getElementById('descuento_vista_previa');
                var etiqueta = document.getElementById('descuento_cantidad_etiqueta');

                function digitos(texto) {
                    return String(texto == null ? '' : texto).replace(/\D/g, '');
                }

                // "$ 10.000" cuando el descuento es en pesos; solo el número si es porcentaje.
                function conFormato(texto) {
                    var d = digitos(texto).replace(/^0+(?=\d)/, '');

                    if (tipo.value !== 'valor') { return d.slice(0, 2); }

                    return d === '' ? '' : '$ ' + d.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                }

                // Da formato sin que el cursor salte al final mientras se escribe.
                function formatear() {
                    var posicion = cantidad.selectionStart;
                    var aLaDerecha = posicion == null ? 0 : digitos(cantidad.value.slice(posicion)).length;
                    var formateado = conFormato(cantidad.value);
                    cantidad.value = formateado;

                    if (posicion != null && document.activeElement === cantidad) {
                        var cursor = formateado.length;
                        var vistos = 0;
                        while (cursor > 0 && vistos < aLaDerecha) {
                            cursor--;
                            if (/\d/.test(formateado.charAt(cursor))) { vistos++; }
                        }
                        cantidad.setSelectionRange(cursor, cursor);
                    }
                }

                function numero() {
                    var d = digitos(cantidad.value);
                    return d === '' ? NaN : parseInt(d, 10);
                }

                // Mismo cálculo que el servidor (que es quien decide el valor final).
                function nuevoValor() {
                    var n = numero();

                    if (tipo.value === 'quitar') { return original; }
                    if (isNaN(n) || n < 1) { return null; }

                    return tipo.value === 'porcentaje' ? Math.round(original * (100 - n) / 100) : original - n;
                }

                function error(valor) {
                    if (valor === null) { return 'Indica de cuánto es el descuento.'; }
                    if (tipo.value === 'porcentaje' && numero() > 99) { return 'El porcentaje va de 1 a 99.'; }
                    if (valor < minimo) { return 'El valor a cobrar no puede quedar por debajo de ' + pesos(minimo) + '.'; }
                    if (valor === actual) { return 'El cobro ya tiene ese valor.'; }
                    return null;
                }

                function pintar() {
                    var quitar = tipo.value === 'quitar';
                    cantidad.disabled = quitar;
                    motivo.disabled = quitar;

                    etiqueta.textContent = tipo.value === 'valor' ? 'Descuento en pesos' : (quitar ? 'Descuento' : 'Porcentaje de descuento (1 a 99)');
                    cantidad.placeholder = tipo.value === 'valor' ? '$ 0' : (quitar ? '' : '0');
                    if (quitar) { cantidad.value = ''; } else { formatear(); }

                    var valor = nuevoValor();

                    if (quitar) {
                        vista.textContent = 'La mensualidad vuelve a ' + pesos(original) + '.';
                    } else if (valor === null) {
                        vista.textContent = 'Valor de la mensualidad: ' + pesos(original) + '.';
                    } else {
                        vista.textContent = error(valor) || ('Se cobrará ' + pesos(valor) + ' en vez de ' + pesos(original) + ' (descuento de ' + pesos(original - valor) + ').');
                    }
                }

                // Al cambiar de tipo el número escrito ya no significa lo mismo: se limpia.
                tipo.addEventListener('change', function () {
                    cantidad.value = '';
                    pintar();
                });
                cantidad.addEventListener('input', pintar);
                pintar();

                descuento.addEventListener('submit', function (evento) {
                    evento.preventDefault();
                    if (descuento.dataset.enviado) { return; }

                    var valor = nuevoValor();
                    var problema = error(valor);

                    if (problema) {
                        aviso('Revisa el descuento', problema, cantidad);
                        return;
                    }

                    if (tipo.value !== 'quitar' && (motivo.value || '').trim().length < 5) {
                        aviso('Falta el motivo', 'Escribe el motivo del descuento (mínimo 5 caracteres). Queda guardado en la auditoría.', motivo);
                        return;
                    }

                    var nombre = descuento.dataset.nombre.toLowerCase();
                    var lista = tipo.value === 'quitar'
                        ? ['Se retira el descuento: la ' + nombre + ' vuelve a ' + pesos(original) + '.']
                        : [
                            'La ' + nombre + ' se cobrará por ' + pesos(valor) + ' en vez de ' + pesos(original) + ' (descuento de ' + pesos(original - valor) + ').',
                            'Solo aplica a este cobro: el mes siguiente vuelve a su tarifa.',
                            'Se avisa al cliente por correo.'
                        ];

                    lista.push('Queda registrado a tu nombre en la auditoría.');

                    confirmar(descuento, tipo.value === 'quitar' ? '¿Quitar el descuento?' : '¿Aplicar el descuento?', lista,
                        tipo.value === 'quitar' ? 'Sí, quitarlo' : 'Sí, cobrar ' + pesos(valor));
                });
            }
        })();
    </script>
    @endpush
</x-app-layout>