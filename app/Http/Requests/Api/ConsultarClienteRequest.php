<?php

namespace App\Http\Requests\Api;

class ConsultarClienteRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            // Aquí aún no se conoce el tipo: el formato por tipo se valida al crear la orden.
            'documento' => ['required', 'string', 'regex:'.CrearOrdenRequest::DOCUMENTO],
        ];
    }

    public function messages(): array
    {
        return [
            'documento.required' => 'El documento es obligatorio',
            'documento.regex' => 'El documento solo debe contener entre 4 y 16 números',
        ];
    }
}
