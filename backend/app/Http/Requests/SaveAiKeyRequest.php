<?php

namespace App\Http\Requests;

class SaveAiKeyRequest extends ApiFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            // Key provider berupa satu "kata" tanpa spasi, mis. sk-..., AIza..., gsk_...
            'api_key' => ['required', 'string', 'min:8', 'max:500', 'regex:/^[\x21-\x7E]+$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('api_key'))) {
            $this->merge(['api_key' => trim($this->input('api_key'))]);
        }
    }

    public function apiKey(): string
    {
        return (string) $this->validated('api_key');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'api_key.required' => 'API key wajib diisi.',
            'api_key.min'      => 'API key terlalu pendek.',
            'api_key.max'      => 'API key terlalu panjang.',
            'api_key.regex'    => 'API key tidak boleh berisi spasi atau karakter khusus.',
        ];
    }
}
