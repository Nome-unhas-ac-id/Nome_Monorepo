<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Base Form Request untuk API: kegagalan validasi selalu berupa JSON 422.
 */
abstract class ApiFormRequest extends FormRequest
{
    /**
     * Otorisasi dilakukan di middleware/route, bukan di Form Request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Format respons validasi gagal yang konsisten.
     *
     * @throws HttpResponseException
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            new JsonResponse([
                'success' => false,
                'message' => 'Validasi gagal.',
                'data' => null,
                'errors' => $validator->errors()->toArray(),
            ], 422)
        );
    }
}