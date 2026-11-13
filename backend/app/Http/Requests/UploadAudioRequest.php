<?php

namespace App\Http\Requests;

class UploadAudioRequest extends ApiFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'audio' => ['required', 'file', 'mimes:mp3,wav,m4a,ogg', 'max:102400'],
        ];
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
        ];
    }
}