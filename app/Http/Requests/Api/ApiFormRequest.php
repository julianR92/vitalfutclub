<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Base de las validaciones de la API: responde con el mismo formato que el
 * resto de endpoints ({ success, message, errors }) en lugar de redirigir.
 */
abstract class ApiFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => 'datos_invalidos',
            'message' => 'Datos de entrada inválidos',
            'errors' => $validator->errors(),
        ], 422));
    }
}
