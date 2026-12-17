<?php

namespace App\Http\Requests;

use App\Models\AudioJob;

class UploadAudioRequest extends ApiFormRequest
{
    private const PROVIDER_RULE = ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9-]+$/'];

    private const MODEL_RULE = ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/@+-]*$/'];

    /**
     * Provider dan model opsional; kosong berarti default layanan AI.
     * Layanan AI yang memutuskan pilihan mana yang tersedia (GET /api/ai/providers).
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'audio'        => ['required', 'file', 'mimes:mp3,wav,m4a,ogg', 'max:102400'],
            'stt_provider' => self::PROVIDER_RULE,
            'stt_model'    => self::MODEL_RULE,
            'llm_provider' => self::PROVIDER_RULE,
            'llm_model'    => self::MODEL_RULE,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function aiChoice(): array
    {
        return AudioJob::aiChoiceFrom($this->validated());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'audio.required' => 'Berkas audio wajib diunggah.',
            'audio.file'     => 'Unggahan harus berupa berkas.',
            'audio.mimes'    => 'Format audio harus mp3, wav, m4a, atau ogg.',
            'audio.max'      => 'Ukuran audio maksimal 100 MB.',
            '*_provider.regex' => 'Nama provider tidak valid.',
            '*_provider.max'   => 'Nama provider terlalu panjang.',
            '*_model.regex'    => 'Nama model tidak valid.',
            '*_model.max'      => 'Nama model terlalu panjang.',
        ];
    }
}
