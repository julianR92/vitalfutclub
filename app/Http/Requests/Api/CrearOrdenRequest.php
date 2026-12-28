<?php

namespace App\Http\Requests\Api;

use Carbon\Carbon;
use Illuminate\Validation\Rule;

/**
 * Compra de un plan desde la landing. Solo valida forma y rangos: el precio,
 * las fechas de fin y la sede se calculan en el servidor (CheckoutService).
 */
class CrearOrdenRequest extends ApiFormRequest
{
    /** Letras (con tildes y ñ) y espacios: lo que admite la pasarela en nombres. */
    const SOLO_LETRAS = '/^[\pL\s]+$/u';

    /** Celular colombiano: 10 dígitos que empiezan por 3. */
    const CELULAR = '/^3[0-9]{9}$/';

    /**
     * Formato del documento según su tipo (código de la pasarela). Son los
     * patrones de PlacetoPay limitados a dígitos, porque el panel y el
     * ingreso por QR trabajan con documento numérico.
     */
    const PATRONES_DOCUMENTO = [
        'CC' => '/^[1-9][0-9]{3,9}$/',
        'TI' => '/^[1-9][0-9]{4,11}$/',
        'CE' => '/^[1-9][0-9]{3,7}$/',
        'PPN' => '/^[0-9]{4,16}$/',
    ];

    /** Sin tipo (cliente que ya existe): cualquier documento que quepa en alguno. */
    const DOCUMENTO = '/^[0-9]{4,16}$/';

    const MENSAJES_DOCUMENTO = [
        'CC' => 'La cédula de ciudadanía debe tener entre 4 y 10 números y no empezar por 0',
        'TI' => 'La tarjeta de identidad debe tener entre 5 y 12 números y no empezar por 0',
        'CE' => 'La cédula de extranjería debe tener entre 4 y 8 números y no empezar por 0',
        'PPN' => 'El pasaporte debe tener entre 4 y 16 números',
    ];

    /** Un pago único puede empezar hoy o, como máximo, este número de meses después. */
    const MESES_MAX_INICIO = 1;

    public function rules(): array
    {
        // Mes calendario sin desbordar (31 de enero + 1 mes = 28 de febrero),
        // igual que `sumarMeses` en la landing.
        $hoy = Carbon::today();
        $limiteInicio = $hoy->copy()->addMonthsNoOverflow(self::MESES_MAX_INICIO);

        return [
            'plan_id' => ['required', 'integer', 'min:1'],
            'documento' => ['required', 'string', 'regex:'.self::DOCUMENTO, function ($atributo, $valor, $fallar) {
                $this->validarDocumentoPorTipo($valor, $fallar);
            }],
            'tipo_doc' => ['nullable', 'string', Rule::in(array_keys((array) config('pagos.tipos_documento')))],

            // Solo se usan si el documento no existe (cliente nuevo).
            'cliente' => ['nullable', 'array'],
            'cliente.nombres' => ['nullable', 'string', 'min:2', 'max:25', 'regex:'.self::SOLO_LETRAS],
            'cliente.apellidos' => ['nullable', 'string', 'min:2', 'max:25', 'regex:'.self::SOLO_LETRAS],
            'cliente.correo' => ['nullable', 'string', 'email:rfc', 'max:150'],
            'cliente.telefono' => ['nullable', 'string', 'regex:'.self::CELULAR],
            'cliente.fecha_nacimiento' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:1920-01-01'],
            'cliente.direccion' => ['nullable', 'string', 'max:150'],

            'incluir_seguro' => ['nullable', 'boolean'],
            // Solo pago único; el débito automático inicia el día del pago.
            'fecha_inicio' => [
                'nullable', 'date_format:Y-m-d',
                'after_or_equal:'.$hoy->toDateString(),
                'before_or_equal:'.$limiteInicio->toDateString(),
            ],

            'acepta_terminos' => ['required', 'boolean'],
            'acepta_tratamiento_datos' => ['required', 'boolean'],
            'acepta_debito_automatico' => ['nullable', 'boolean'],
        ];
    }

    /**
     * El documento debe cumplir el formato de su tipo. La pasarela valida lo
     * mismo: un documento que no encaje haría fallar la sesión de pago.
     */
    private function validarDocumentoPorTipo($documento, \Closure $fallar): void
    {
        $tipo = $this->input('tipo_doc');

        if (! is_string($documento) || ! is_string($tipo) || trim($tipo) === '') {
            return;
        }

        $codigo = ((array) config('pagos.tipos_documento'))[trim($tipo)] ?? null;

        if ($codigo !== null && isset(self::PATRONES_DOCUMENTO[$codigo]) && preg_match(self::PATRONES_DOCUMENTO[$codigo], $documento) !== 1) {
            $fallar(self::MENSAJES_DOCUMENTO[$codigo]);
        }
    }

    public function messages(): array
    {
        return [
            'documento.regex' => 'El documento solo debe contener entre 4 y 16 números',
            'cliente.nombres.regex' => 'Los nombres solo pueden contener letras y espacios',
            'cliente.nombres.max' => 'Los nombres no pueden superar 25 caracteres',
            'cliente.apellidos.regex' => 'Los apellidos solo pueden contener letras y espacios',
            'cliente.apellidos.max' => 'Los apellidos no pueden superar 25 caracteres',
            'cliente.correo.email' => 'El correo electrónico no es válido',
            'cliente.telefono.regex' => 'El celular debe tener 10 números y empezar por 3',
            'cliente.fecha_nacimiento.date_format' => 'La fecha de nacimiento debe tener el formato AAAA-MM-DD',
            'fecha_inicio.after_or_equal' => 'La fecha de inicio debe ser hoy o posterior',
            'fecha_inicio.before_or_equal' => 'La fecha de inicio no puede ser posterior a un mes desde hoy',
            'tipo_doc.in' => 'El tipo de documento no es válido',
        ];
    }
}
