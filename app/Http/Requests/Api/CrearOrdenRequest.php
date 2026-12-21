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
    const SOLO_LETRAS = '/^[\pL\s\'\.\-]+$/u';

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
            'documento' => ['required', 'string', 'regex:/^[0-9]{5,15}$/'],
            'tipo_doc' => ['nullable', 'string', Rule::in(array_keys((array) config('pagos.tipos_documento')))],

            // Solo se usan si el documento no existe (cliente nuevo).
            'cliente' => ['nullable', 'array'],
            'cliente.nombres' => ['nullable', 'string', 'min:2', 'max:25', 'regex:'.self::SOLO_LETRAS],
            'cliente.apellidos' => ['nullable', 'string', 'min:2', 'max:25', 'regex:'.self::SOLO_LETRAS],
            'cliente.correo' => ['nullable', 'string', 'email:rfc', 'max:150'],
            'cliente.telefono' => ['nullable', 'string', 'regex:/^[0-9]{7,12}$/'],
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

    public function messages(): array
    {
        return [
            'documento.regex' => 'El documento solo debe contener entre 5 y 15 números',
            'cliente.nombres.regex' => 'Los nombres solo pueden contener letras',
            'cliente.nombres.max' => 'Los nombres no pueden superar 25 caracteres',
            'cliente.apellidos.regex' => 'Los apellidos solo pueden contener letras',
            'cliente.apellidos.max' => 'Los apellidos no pueden superar 25 caracteres',
            'cliente.correo.email' => 'El correo electrónico no es válido',
            'cliente.telefono.regex' => 'El teléfono debe tener entre 7 y 12 números',
            'cliente.fecha_nacimiento.date_format' => 'La fecha de nacimiento debe tener el formato AAAA-MM-DD',
            'fecha_inicio.after_or_equal' => 'La fecha de inicio debe ser hoy o posterior',
            'fecha_inicio.before_or_equal' => 'La fecha de inicio no puede ser posterior a un mes desde hoy',
            'tipo_doc.in' => 'El tipo de documento no es válido',
        ];
    }
}
