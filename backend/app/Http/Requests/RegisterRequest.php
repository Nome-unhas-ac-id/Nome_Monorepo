<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends ApiFormRequest
{
    /**
     * Rapikan input sebelum divalidasi: email huruf kecil, spasi dibuang.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }

        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $code = (string) config('services.registration.code');

        return [
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::min(8)->letters()->numbers()],

            // Wajib hanya bila kode pendaftaran dikonfigurasi di .env
            'registration_code' => [
                $code !== '' ? 'required' : 'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail) use ($code): void {
                    if ($code !== '' && ! hash_equals($code, (string) $value)) {
                        $fail('Kode pendaftaran salah.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required'              => 'Nama wajib diisi.',
            'email.required'             => 'Email wajib diisi.',
            'email.email'                => 'Format email tidak valid.',
            'email.unique'               => 'Email sudah terdaftar.',
            'password.required'          => 'Password wajib diisi.',
            'password.confirmed'         => 'Konfirmasi password tidak cocok.',
            'password.max'               => 'Password maksimal 72 karakter.',
            'password.min'               => 'Password minimal 8 karakter.',
            'password.letters'           => 'Password harus mengandung huruf.',
            'password.numbers'           => 'Password harus mengandung angka.',
            'registration_code.required' => 'Kode pendaftaran wajib diisi.',
        ];
    }
}