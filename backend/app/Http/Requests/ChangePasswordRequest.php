<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rules\Password;

class ChangePasswordRequest extends ApiFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:255'],
            'password'         => ['required', 'string', 'max:72', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.required' => 'Password saat ini wajib diisi.',
            'password.required'         => 'Password baru wajib diisi.',
            'password.confirmed'        => 'Konfirmasi password tidak cocok.',
            'password.different'        => 'Password baru harus berbeda dari password saat ini.',
            'password.max'              => 'Password maksimal 72 karakter.',
            'password.min'              => 'Password minimal 8 karakter.',
            'password.letters'          => 'Password harus mengandung huruf.',
            'password.numbers'          => 'Password harus mengandung angka.',
        ];
    }
}