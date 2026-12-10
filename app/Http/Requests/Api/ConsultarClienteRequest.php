<?php

namespace App\Http\Requests\Api;

class ConsultarClienteRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'documento' => ['required', 'string', 'regex:/^[0-9]{5,15}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'documento.required' => 'El documento es obligatorio',
            'documento.regex' => 'El documento solo debe contener entre 5 y 15 números',
        ];
    }
}
