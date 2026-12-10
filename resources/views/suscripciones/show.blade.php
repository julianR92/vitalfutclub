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
                        </div>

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
                                    @if($suscripcion->motivo_baja) (motivo: {{ $suscripcion->motivo_baja }}) @endif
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
                                        <th class="px-3 py-2">Detalle</th>
                                        <th class="px-3 py-2"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse($cobros as $cobro)
                                        <tr>
                                            <td class="px-3 py-2">{{ ucfirst($cobro->concepto) }} {{ $cobro->numero_ciclo }}</td>
                                            <td class="px-3 py-2 whitespace-nowrap">{{ optional($cobro->periodo_desde)->toDateString() }} → {{ optional($cobro->periodo_hasta)->toDateString() }}</td>
                                            <td class="px-3 py-2">{{ $pesos($cobro->monto) }}</td>
                                            <td class="px-3 py-2 whitespace-nowrap">
                                                {{ $cobro->fecha_programada->toDateString() }}
                                                @if($cobro->proximo_intento)<br><span class="text-xs text-gray-500">Reintento: {{ $cobro->proximo_intento->toDateString() }}</span>@endif
                                            </td>
                                            <td class="px-3 py-2"><span class="px-2 py-1 rounded text-xs {{ $colorCobro[$cobro->estado] ?? '' }}">{{ str_replace('_', ' ', $cobro->estado) }}</span></td>
                                            <td class="px-3 py-2">{{ $cobro->intentos }}</td>
                                            <td class="px-3 py-2 text-xs">{{ $cobro->mensaje }}</td>
                                            <td class="px-3 py-2 text-right">
                                                @if($cobro->estado === 'programado' && ! $cobro->fecha_programada->isFuture())
                                                    <form method="POST" action="{{ route('suscripciones.cobros.reintentar', $cobro) }}" data-cobrar-ahora
                                                          data-concepto="{{ $cobro->concepto }}" data-numero="{{ $cobro->numero_ciclo }}"
                                                          data-monto="{{ $cobro->monto }}" data-intentos="{{ $cobro->intentos }}">
                                                        @csrf
                                                        {{-- El envío lo intercepta la confirmación (script al final de la vista). --}}
                                                        <button type="submit" title="Cobrar con la tarjeta inscrita; pide confirmación antes de cobrar"
                                                                class="inline-flex items-center bg-black hover:bg-gray-700 text-white text-xs font-semibold px-3 py-2 rounded shadow-sm whitespace-nowrap transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500 disabled:opacity-50 disabled:cursor-not-allowed">
                                                            <i class="fas fa-credit-card mr-2"></i>{{ $cobro->intentos > 0 ? 'Reintentar cobro' : 'Cobrar ahora' }}
                                                        </button>
                                                    </form>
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
                                            <td class="px-3 py-2">{{ $pesos($t->monto) }}</td>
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
                                        <th class="px-3 py-2">Origen</th>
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
                                            <td class="px-3 py-2">{{ $a->origen }}</td>
                                            <td class="px-3 py-2">{{ $a->entidad_tipo }} #{{ $a->entidad_id }}</td>
                                            <td class="px-3 py-2">{{ str_replace('_', ' ', $a->evento) }}</td>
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
                return $cobro->concepto === 'mensualidad' && $cobro->estado === 'programado';
            });

            $datosCancelacion = [
                'cliente' => optional($suscripcion->persona)->nombre_completo,
                'plan' => optional($suscripcion->plan)->nombre_plan,
                'tarjeta' => $suscripcion->token ? $suscripcion->token->descripcion : null,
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
                        lista.push('El cliente sigue entrenando hasta el ' + (datos.finPeriodo || 'fin del periodo pagado') + '.');
                        if (datos.sinPreaviso.multa > 0) {
                            lista.push('Se cobra una multa de ' + pesos(datos.sinPreaviso.multa) + ' a la tarjeta inscrita.');
                        }
                        lista.push('La tarjeta inscrita se elimina cuando no queden cobros pendientes.');
                    } else {
                        lista.push('La cancelación queda efectiva el ' + datos.preaviso.efectiva + ' (preaviso de ' + datos.preaviso.dias + ' días).');
                        if (datos.pendiente && datos.preaviso.cobraPendiente) {
                            lista.push('Todavía se cobra la mensualidad del ' + datos.pendiente.fecha + ' por ' + pesos(datos.pendiente.monto) + ', y cualquier otra anterior a la fecha efectiva.');
                        } else {
                            lista.push('No queda ninguna mensualidad por cobrar antes de esa fecha.');
                        }
                        if (datos.preaviso.multa > 0) {
                            lista.push('Se cobra una multa de ' + pesos(datos.preaviso.multa) + ' a la tarjeta inscrita.');
                        }
                        lista.push('El cliente entrena hasta que termine el último periodo pagado; después se elimina la tarjeta.');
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
                var lista = [];

                lista.push('Se cobra ahora ' + (nombres[cobro.concepto] || cobro.concepto)
                    + (cobro.concepto === 'multa' ? '' : ' ' + cobro.numero)
                    + ' por ' + pesos(cobro.monto)
                    + (contexto.tarjeta ? ' a la ' + contexto.tarjeta + '.' : ' a la tarjeta inscrita.'));
                lista.push('Es el intento ' + intento + ' de ' + contexto.maximo + '.');

                if (!esUltimo) {
                    lista.push('Si la tarjeta lo rechaza, queda programado otro intento.');
                } else if (cobro.concepto === 'mensualidad') {
                    lista.push('Es el último intento: si la tarjeta lo rechaza, el plan se da de baja y se elimina la tarjeta.');
                } else {
                    lista.push('Es el último intento: si la tarjeta lo rechaza, el cobro queda como fallido y se avisa a administración.');
                }

                lista.push('Si se aprueba, el cliente recibe el correo con el comprobante.');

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
</x-app-layout>