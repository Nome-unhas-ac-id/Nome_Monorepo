<?php

namespace App\Http\Requests;

class DownloadLocalModelRequest extends ApiFormRequest
{
    /**
     * Daftar model yang boleh diunduh ditetapkan layanan AI; di sini hanya bentuknya.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'kind'  => ['required', 'in:stt,llm'],
            'model' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]*$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kind.required'  => 'Jenis model wajib diisi.',
            'kind.in'        => 'Jenis model harus stt atau llm.',
            'model.required' => 'Nama model wajib diisi.',
            'model.regex'    => 'Nama model tidak valid.',
            'model.max'      => 'Nama model terlalu panjang.',
        ];
    }
}
