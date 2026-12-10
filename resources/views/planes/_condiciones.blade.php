{{--
    Condiciones de cobro del plan: débito automático (cuánto se cobra cada mes,
    duración, permanencia y cancelación), seguro y acceso a sedes.
    Se incluye en planes/create y planes/edit. $plan es opcional.

    Dinero: los campos con data-moneda se muestran como "$ 149.900" y el
    servidor los convierte a entero (PlanController::normalizarDinero).

    Precios por mes: el formulario pide "valor de la mensualidad" y, si hay
    promoción, "los primeros N meses a $X". PlanController los convierte a los
    tramos de plan_tarifas (mes_desde / mes_hasta / valor).
--}}
@php
    $plan = $plan ?? null;
    $input = 'w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500';
    $seguroModo = old('seguro_modo', $plan->seguro_modo ?? 'no_aplica');

    // Tramos guardados -> "valor de la mensualidad" + "precios especiales de los primeros meses".
    $tramos = $plan ? \App\Services\Pagos\TarifaCalculator::normalizar($plan->tarifas) : [];
    $valorMensualGuardado = '';
    $promosGuardadas = [];

    if (! empty($tramos)) {
        $ultimo = $tramos[count($tramos) - 1];

        if ($ultimo['mes_hasta'] === null) {
            $valorMensualGuardado = $ultimo['valor'];
            array_pop($tramos);
        }

        foreach ($tramos as $tramo) {
            $promosGuardadas[] = ['meses' => $tramo['mes_hasta'] - $tramo['mes_desde'] + 1, 'valor' => $tramo['valor']];
        }
    }

    // Tras un error de validación se respeta lo que el usuario había escrito.
    $hayAnterior = session()->hasOldInput();
    $valorMensual = $hayAnterior ? old('valor_mensual') : $valorMensualGuardado;
    $promos = array_values($hayAnterior ? (array) old('promos', []) : $promosGuardadas);
    $conPromo = ! empty($promos);

    // La mensualidad es automática (valor del plan menos su descuento) salvo
    // que se haya escrito un valor distinto a propósito.
    $automatica = $plan ? (int) round($plan->precio_final) : null;
    $mensualidadManual = $hayAnterior
        ? filled(old('valor_mensual'))
        : ($valorMensualGuardado !== '' && (int) $valorMensualGuardado !== $automatica);
@endphp

<div class="mt-8 grid grid-cols-1 md:grid-cols-2 gap-6">
    {{-- Débito automático --}}
    <div id="bloque-debito" class="space-y-4 border border-gray-200 rounded-lg p-4">
        <h3 class="text-base font-semibold text-gray-800">
            <i class="fas fa-sync-alt mr-1"></i>Débito automático
        </h3>
        <p class="text-xs text-gray-500">
            Aplica solo a planes de tipo Suscripción: la tarjeta se inscribe una vez y el sistema cobra cada mes.
        </p>

        {{-- 1. Cuánto se cobra cada mes --}}
        <div class="border-t border-gray-200 pt-4">
            <h4 class="text-sm font-semibold text-gray-800 mb-2">1. ¿Cuánto se cobra cada mes?</h4>

            <label for="valor_mensual" class="block text-sm font-medium text-gray-700 mb-2">Valor de la mensualidad</label>
            <input type="text" inputmode="numeric" autocomplete="off" data-moneda placeholder="$ 0"
                   name="valor_mensual" id="valor_mensual"
                   class="{{ $input }} @error('valor_mensual') border-red-500 @enderror"
                   value="{{ $mensualidadManual ? $valorMensual : '' }}">
            <p id="ayuda-mensualidad" class="text-xs text-gray-500 mt-1"></p>
            @error('valor_mensual')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror

            <div class="flex items-center mt-2">
                <input type="checkbox" id="mensualidad_manual" class="w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500"
                       {{ $mensualidadManual ? 'checked' : '' }}>
                <label for="mensualidad_manual" class="ml-2 block text-sm font-medium text-gray-700">
                    Cobrar un valor distinto al del plan
                </label>
            </div>

            <div class="flex items-center mt-4">
                <input type="checkbox" id="con_promo" class="w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500"
                       {{ $conPromo ? 'checked' : '' }}>
                <label for="con_promo" class="ml-2 block text-sm font-medium text-gray-700">
                    Los primeros meses tienen un precio especial (promoción)
                </label>
            </div>

            <div id="bloque-promos" class="mt-2" style="{{ $conPromo ? '' : 'display:none' }}">
                <p class="text-xs text-gray-500 mb-2">
                    Indica cuántos meses dura el precio especial y cuánto se cobra en cada uno.
                    Ejemplo: <b>los primeros 2 meses a $ 75.000</b>; después se cobra el valor de la mensualidad.
                </p>

                <div id="promos-lista">
                    @foreach($promos as $i => $promo)
                        <div data-promo style="display:flex;align-items:center;flex-wrap:wrap;gap:.5rem;margin-bottom:.5rem">
                            <span class="text-sm text-gray-700" data-promo-texto style="min-width:6.5rem">Los primeros</span>
                            <input type="number" min="1" max="120" step="1" name="promos[{{ $i }}][meses]" data-promo-meses
                                   value="{{ $promo['meses'] ?? '' }}" class="{{ $input }}" style="width:4.5rem" aria-label="Número de meses">
                            <span class="text-sm text-gray-700" data-promo-unidad>meses a</span>
                            <input type="text" inputmode="numeric" autocomplete="off" data-moneda placeholder="$ 0"
                                   name="promos[{{ $i }}][valor]" data-promo-valor
                                   value="{{ $promo['valor'] ?? '' }}" class="{{ $input }}" style="width:9rem" aria-label="Valor por mes">
                            <span class="text-sm text-gray-700">cada mes</span>
                            <button type="button" class="text-red-600" data-quitar-promo title="Quitar este precio"><i class="fas fa-trash"></i></button>
                        </div>
                    @endforeach
                </div>

                <button type="button" id="btn-agregar-promo" class="bg-black hover:bg-gray-700 text-white text-xs px-3 py-1 rounded">
                    <i class="fas fa-plus mr-1"></i>Agregar otro precio especial
                </button>
            </div>

            @foreach(array_merge((array) $errors->get('tarifas'), (array) $errors->get('promos'), \Illuminate\Support\Arr::flatten($errors->get('promos.*'))) as $mensaje)
                <p class="text-red-500 text-xs mt-1">{{ $mensaje }}</p>
            @endforeach

            {{-- Resumen en vivo --}}
            <div class="bg-blue-50 p-4 rounded-lg border border-blue-200 mt-4">
                <h4 class="text-sm font-semibold text-blue-800 mb-2">
                    <i class="fas fa-calendar-check mr-1"></i>Así se le cobra al cliente
                </h4>
                <ul id="resumen-cobros" class="text-sm text-blue-800 space-y-1"></ul>
                <p id="resumen-aviso" class="text-red-500 text-xs mt-2" style="display:none"></p>
                <p class="text-xs text-blue-700 mt-2">
                    El mes 1 se cobra el día que el cliente inscribe su tarjeta; los siguientes, ese mismo día de cada mes.
                </p>
            </div>
        </div>

        {{-- 2. Duración y cancelación --}}
        <div class="border-t border-gray-200 pt-4">
            <h4 class="text-sm font-semibold text-gray-800 mb-2">2. Duración y cancelación</h4>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label for="duracion_meses" class="block text-sm font-medium text-gray-700 mb-2">Duración (meses)</label>
                    <input type="number" name="duracion_meses" id="duracion_meses" min="1" max="120"
                           class="{{ $input }} @error('duracion_meses') border-red-500 @enderror"
                           value="{{ old('duracion_meses', $plan->duracion_meses ?? '') }}" placeholder="Indefinido">
                    <p class="text-xs text-gray-500 mt-1">Vacío = se cobra mes a mes hasta que el cliente cancele.</p>
                    @error('duracion_meses')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="permanencia_meses" class="block text-sm font-medium text-gray-700 mb-2">Permanencia mínima (meses)</label>
                    <input type="number" name="permanencia_meses" id="permanencia_meses" min="0" max="120"
                           class="{{ $input }} @error('permanencia_meses') border-red-500 @enderror"
                           value="{{ old('permanencia_meses', $plan->permanencia_meses ?? 0) }}">
                    <p class="text-xs text-gray-500 mt-1">0 = sin fidelidad.</p>
                    @error('permanencia_meses')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="preaviso_cancelacion_dias" class="block text-sm font-medium text-gray-700 mb-2">Preaviso de cancelación (días)</label>
                    <input type="number" name="preaviso_cancelacion_dias" id="preaviso_cancelacion_dias" min="0" max="365"
                           class="{{ $input }} @error('preaviso_cancelacion_dias') border-red-500 @enderror"
                           value="{{ old('preaviso_cancelacion_dias', $plan->preaviso_cancelacion_dias ?? 30) }}">
                    @error('preaviso_cancelacion_dias')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="multa_cancelacion_valor" class="block text-sm font-medium text-gray-700 mb-2">Multa por cancelación</label>
                    <input type="text" inputmode="numeric" autocomplete="off" data-moneda placeholder="$ 0"
                           name="multa_cancelacion_valor" id="multa_cancelacion_valor"
                           class="{{ $input }} @error('multa_cancelacion_valor') border-red-500 @enderror"
                           value="{{ old('multa_cancelacion_valor', $plan->multa_cancelacion_valor ?? 0) }}">
                    <p class="text-xs text-gray-500 mt-1">$ 0 = sin multa.</p>
                    @error('multa_cancelacion_valor')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
                </div>
            </div>
        </div>
    </div>

    {{-- Seguro y sedes --}}
    <div class="space-y-4 border border-gray-200 rounded-lg p-4">
        <h3 class="text-base font-semibold text-gray-800">
            <i class="fas fa-shield-alt mr-1"></i>Seguro
        </h3>

        <div>
            <label for="seguro_modo" class="block text-sm font-medium text-gray-700 mb-2">¿El plan cobra seguro?</label>
            <select name="seguro_modo" id="seguro_modo" class="{{ $input }} @error('seguro_modo') border-red-500 @enderror">
                <option value="no_aplica" {{ $seguroModo === 'no_aplica' ? 'selected' : '' }}>No aplica</option>
                <option value="opcional" {{ $seguroModo === 'opcional' ? 'selected' : '' }}>Opcional (lo elige el cliente al comprar)</option>
                <option value="obligatorio" {{ $seguroModo === 'obligatorio' ? 'selected' : '' }}>Obligatorio</option>
            </select>
            @error('seguro_modo')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror

            <div class="bg-blue-50 p-4 rounded-lg border border-blue-200 mt-2">
                <p class="text-xs text-blue-800">
                    <i class="fas fa-info-circle mr-1"></i><b>El seguro solo aplica a las compras hechas por la página web.</b>
                    Si asignas este plan desde la plataforma (botón "Asignar"), el seguro no se cobra, no aparece en la factura
                    y no queda registrado ni programado: debe manejarse por fuera del sistema.
                </p>
            </div>
        </div>

        <div id="bloque-seguro" class="grid grid-cols-3 gap-4">
            <div>
                <label for="seguro_valor" class="block text-sm font-medium text-gray-700 mb-2">Valor</label>
                <input type="text" inputmode="numeric" autocomplete="off" data-moneda placeholder="$ 0"
                       name="seguro_valor" id="seguro_valor"
                       class="{{ $input }} @error('seguro_valor') border-red-500 @enderror"
                       value="{{ old('seguro_valor', $plan->seguro_valor ?? 59000) }}">
                @error('seguro_valor')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="seguro_dias_cobro" class="block text-sm font-medium text-gray-700 mb-2">Se cobra a los (días)</label>
                <input type="number" name="seguro_dias_cobro" id="seguro_dias_cobro" min="0" max="365"
                       class="{{ $input }} @error('seguro_dias_cobro') border-red-500 @enderror"
                       value="{{ old('seguro_dias_cobro', $plan->seguro_dias_cobro ?? 15) }}">
                @error('seguro_dias_cobro')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="seguro_vigencia_meses" class="block text-sm font-medium text-gray-700 mb-2">Vigencia (meses)</label>
                <input type="number" name="seguro_vigencia_meses" id="seguro_vigencia_meses" min="1" max="60"
                       class="{{ $input }} @error('seguro_vigencia_meses') border-red-500 @enderror"
                       value="{{ old('seguro_vigencia_meses', $plan->seguro_vigencia_meses ?? 12) }}">
                @error('seguro_vigencia_meses')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>
            <p class="text-xs text-gray-500" style="grid-column:1 / -1">
                En débito automático el seguro se cobra aparte con la tarjeta inscrita, los días indicados después del primer pago
                (0 = el mismo día). En pago único se suma al pago inicial.
            </p>
        </div>

        <div class="flex items-center pt-2 border-t border-gray-200">
            <input type="checkbox" name="acceso_todas_sedes" id="acceso_todas_sedes" value="1"
                   class="w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500"
                   {{ old('acceso_todas_sedes', $plan->acceso_todas_sedes ?? false) ? 'checked' : '' }}>
            <label for="acceso_todas_sedes" class="ml-2 block text-sm font-medium text-gray-700">
                <i class="fas fa-map-marked-alt mr-1"></i>Permite entrenar en cualquier sede
            </label>
        </div>
    </div>
</div>

<template id="plantilla-promo">
    <div data-promo style="display:flex;align-items:center;flex-wrap:wrap;gap:.5rem;margin-bottom:.5rem">
        <span class="text-sm text-gray-700" data-promo-texto style="min-width:6.5rem">Los primeros</span>
        <input type="number" min="1" max="120" step="1" data-promo-meses value="1" class="{{ $input }}" style="width:4.5rem" aria-label="Número de meses">
        <span class="text-sm text-gray-700" data-promo-unidad>mes a</span>
        <input type="text" inputmode="numeric" autocomplete="off" data-moneda placeholder="$ 0" data-promo-valor class="{{ $input }}" style="width:9rem" aria-label="Valor por mes">
        <span class="text-sm text-gray-700">cada mes</span>
        <button type="button" class="text-red-600" data-quitar-promo title="Quitar este precio"><i class="fas fa-trash"></i></button>
    </div>
</template>

<script>
    (function () {
        /* ------------------------------------------------------------------
         | Dinero en formato colombiano: "$ 149.900"
         | ---------------------------------------------------------------- */
        function digitos(texto) {
            return String(texto == null ? '' : texto).replace(/\D+/g, '');
        }

        function pesos(valor) {
            var d = digitos(valor).replace(/^0+(?=\d)/, '');
            return d === '' ? '' : '$ ' + d.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        }

        function entero(valor) {
            var d = digitos(valor);
            return d === '' ? 0 : parseInt(d, 10);
        }

        // Da formato sin que el cursor salte al final mientras se escribe.
        function formatearCampo(campo) {
            var posicion = campo.selectionStart;
            var digitosALaDerecha = posicion == null ? 0 : digitos(campo.value.slice(posicion)).length;
            var formateado = pesos(campo.value);
            campo.value = formateado;

            if (posicion != null && document.activeElement === campo) {
                var cursor = formateado.length;
                var vistos = 0;
                while (cursor > 0 && vistos < digitosALaDerecha) {
                    cursor--;
                    if (/\d/.test(formateado.charAt(cursor))) { vistos++; }
                }
                campo.setSelectionRange(cursor, cursor);
            }
        }

        // Los valores que vienen de la base llegan como "149900" o "149900.00".
        document.querySelectorAll('[data-moneda]').forEach(function (campo) {
            campo.value = pesos(String(campo.value).replace(/[.,]\d{1,2}$/, ''));
        });

        document.addEventListener('input', function (evento) {
            if (evento.target.matches && evento.target.matches('[data-moneda]')) {
                formatearCampo(evento.target);
            }
        });

        /* ------------------------------------------------------------------
         | Precios especiales de los primeros meses
         | ---------------------------------------------------------------- */
        var lista = document.getElementById('promos-lista');
        var plantilla = document.getElementById('plantilla-promo');
        var conPromo = document.getElementById('con_promo');
        var bloquePromos = document.getElementById('bloque-promos');
        var siguiente = lista.querySelectorAll('[data-promo]').length;

        function agregarPromo() {
            var fila = plantilla.content.firstElementChild.cloneNode(true);
            fila.querySelector('[data-promo-meses]').name = 'promos[' + siguiente + '][meses]';
            fila.querySelector('[data-promo-valor]').name = 'promos[' + siguiente + '][valor]';
            siguiente++;
            lista.appendChild(fila);
            return fila;
        }

        function ajustarTextosPromo() {
            lista.querySelectorAll('[data-promo]').forEach(function (fila, indice) {
                var meses = parseInt(fila.querySelector('[data-promo-meses]').value, 10) || 0;
                fila.querySelector('[data-promo-texto]').textContent = indice === 0
                    ? (meses === 1 ? 'El primer' : 'Los primeros')
                    : (meses === 1 ? 'El siguiente' : 'Los siguientes');
                fila.querySelector('[data-promo-unidad]').textContent = meses === 1 ? 'mes a' : 'meses a';
            });
        }

        // Sin promoción los campos no se envían.
        function aplicarPromo() {
            var activa = conPromo.checked;
            bloquePromos.style.display = activa ? '' : 'none';

            if (activa && lista.querySelectorAll('[data-promo]').length === 0) {
                agregarPromo();
            }

            lista.querySelectorAll('input').forEach(function (campo) {
                campo.disabled = !activa;
            });
        }

        conPromo.addEventListener('change', function () { aplicarPromo(); actualizar(); });

        document.getElementById('btn-agregar-promo').addEventListener('click', function () {
            agregarPromo().querySelector('[data-promo-meses]').focus();
            actualizar();
        });

        lista.addEventListener('click', function (evento) {
            var boton = evento.target.closest('[data-quitar-promo]');
            if (!boton) { return; }

            boton.closest('[data-promo]').remove();

            if (lista.querySelectorAll('[data-promo]').length === 0) {
                conPromo.checked = false;
                aplicarPromo();
            }

            actualizar();
        });

        /* ------------------------------------------------------------------
         | Resumen "Así se le cobra al cliente"
         | ---------------------------------------------------------------- */
        var resumen = document.getElementById('resumen-cobros');
        var aviso = document.getElementById('resumen-aviso');

        function rango(desde, hasta) {
            if (desde === hasta) { return 'Mes ' + desde; }
            if (hasta === desde + 1) { return 'Meses ' + desde + ' y ' + hasta; }
            return 'Meses ' + desde + ' al ' + hasta;
        }

        function linea(titulo, valor, variosMeses, nota) {
            var li = document.createElement('li');
            var negrita = document.createElement('b');
            negrita.textContent = titulo + ': ';
            li.appendChild(negrita);
            li.appendChild(document.createTextNode((valor > 0 ? pesos(valor) : 'sin valor') + (variosMeses ? ' cada mes' : '') + (nota ? ' ' + nota : '')));
            resumen.appendChild(li);
        }

        /* Mensualidad: automática (valor del plan menos su descuento) salvo
           que se marque "Cobrar un valor distinto al del plan". En automático
           el campo se bloquea y no se envía: el servidor hace el mismo cálculo. */
        var campoMensualidad = document.getElementById('valor_mensual');
        var mensualidadManual = document.getElementById('mensualidad_manual');
        var ayudaMensualidad = document.getElementById('ayuda-mensualidad');

        function porcentaje(numero) {
            return String(Math.round(numero * 100) / 100).replace('.', ',');
        }

        function aplicarMensualidad(listaPrecio, descuento, conDescuento) {
            var manual = mensualidadManual.checked;

            campoMensualidad.disabled = !manual;
            campoMensualidad.classList.toggle('bg-gray-100', !manual);
            campoMensualidad.classList.toggle('cursor-not-allowed', !manual);

            if (!manual) {
                campoMensualidad.value = pesos(conDescuento);
                ayudaMensualidad.textContent = listaPrecio < 1
                    ? 'Se calcula solo: escribe arriba el valor del plan.'
                    : (descuento > 0
                        ? 'Se calcula solo: valor del plan (' + pesos(listaPrecio) + ') menos el ' + porcentaje(descuento) + ' % de descuento.'
                        : 'Se calcula solo: es el mismo valor del plan (' + pesos(listaPrecio) + ').');

                return conDescuento;
            }

            var escrito = entero(campoMensualidad.value);

            ayudaMensualidad.textContent = 'Se cobrará exactamente este valor cada mes. El valor de arriba queda solo como precio de lista (tachado en la web)'
                + (descuento > 0 ? ' y el ' + porcentaje(descuento) + ' % de descuento no se aplica al cobro.' : '.');

            return escrito || conDescuento;
        }

        mensualidadManual.addEventListener('change', function () {
            if (mensualidadManual.checked) {
                campoMensualidad.disabled = false;
                campoMensualidad.focus();
                campoMensualidad.select();
            }
        });

        function actualizar() {
            ajustarTextosPromo();

            var campoValor = document.getElementById('valor');
            var campoDescuento = document.getElementById('descuento');
            var lista_precio = campoValor ? entero(campoValor.value) : 0;
            var descuento = campoDescuento ? (parseFloat(campoDescuento.value) || 0) : 0;
            var conDescuento = Math.round(lista_precio - lista_precio * (descuento / 100));
            var mensualidad = aplicarMensualidad(lista_precio, descuento, conDescuento);
            var duracion = parseInt(document.getElementById('duracion_meses').value, 10) || null;

            resumen.innerHTML = '';
            aviso.style.display = 'none';
            var mes = 1;
            var incompletas = false;

            if (conPromo.checked) {
                lista.querySelectorAll('[data-promo]').forEach(function (fila) {
                    var meses = parseInt(fila.querySelector('[data-promo-meses]').value, 10) || 0;
                    var valor = entero(fila.querySelector('[data-promo-valor]').value);

                    if (meses < 1 || valor < 1) { incompletas = true; return; }

                    linea(rango(mes, mes + meses - 1), valor, meses > 1, '(precio especial)');
                    mes += meses;
                });
            }

            var mesesPromo = mes - 1;

            if (duracion && mesesPromo > duracion) {
                aviso.textContent = 'Los precios especiales suman ' + mesesPromo + ' meses y el plan dura solo ' + duracion + '. Reduce los meses o amplía la duración.';
                aviso.style.display = '';
            } else if (!duracion) {
                linea(mes === 1 ? 'Todos los meses' : 'Del mes ' + mes + ' en adelante', mensualidad, false, mes === 1 ? '' : 'cada mes, hasta que cancele');
            } else if (mes <= duracion) {
                linea(mes === 1 && duracion > 1 ? 'Meses 1 al ' + duracion : rango(mes, duracion), mensualidad, duracion > mes, '(el mes ' + duracion + ' es el último cobro)');
            }

            if (incompletas && aviso.style.display === 'none') {
                aviso.textContent = 'Completa los meses y el valor de cada precio especial, o quítalo.';
                aviso.style.display = '';
            } else if (mensualidad < 1 && aviso.style.display === 'none' && (!duracion || mes <= duracion)) {
                aviso.textContent = 'Escribe el valor del plan o el valor de la mensualidad.';
                aviso.style.display = '';
            }
        }

        /* ------------------------------------------------------------------
         | Bloques visibles según el tipo de plan y el seguro
         | ---------------------------------------------------------------- */
        function ayudaValor(esSuscripcion) {
            var campoValor = document.getElementById('valor');
            if (!campoValor) { return; }

            var ayuda = document.getElementById('ayuda-valor-lista');
            if (!ayuda) {
                ayuda = document.createElement('p');
                ayuda.id = 'ayuda-valor-lista';
                ayuda.className = 'text-xs text-gray-500 mt-1';
                campoValor.insertAdjacentElement('afterend', ayuda);
            }

            ayuda.textContent = esSuscripcion
                ? 'Precio de lista (la web lo muestra tachado). Lo que se cobra cada mes se define abajo.'
                : 'Lo que paga el cliente una sola vez.';
        }

        window.actualizarCondicionesPlan = function () {
            var tipo = document.getElementById('tipo_plan');
            var esSuscripcion = tipo && tipo.value === 'suscripcion';
            document.getElementById('bloque-debito').style.display = esSuscripcion ? '' : 'none';

            var conSeguro = document.getElementById('seguro_modo').value !== 'no_aplica';
            document.getElementById('bloque-seguro').style.display = conSeguro ? '' : 'none';

            ayudaValor(esSuscripcion);
        };

        document.getElementById('seguro_modo').addEventListener('change', window.actualizarCondicionesPlan);

        var tipoPlan = document.getElementById('tipo_plan');
        if (tipoPlan) {
            tipoPlan.addEventListener('change', window.actualizarCondicionesPlan);
        }

        var formulario = document.getElementById('bloque-debito').closest('form');
        if (formulario) {
            formulario.addEventListener('input', actualizar);
            formulario.addEventListener('change', actualizar);
        }

        aplicarPromo();
        window.actualizarCondicionesPlan();
        actualizar();
    })();
</script>
