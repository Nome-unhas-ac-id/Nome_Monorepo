<?php

namespace App\Http\Requests;

use App\Enums\AttendeeSource;
use Illuminate\Validation\Rule;

class StoreMemoRequest extends ApiFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Data rapat
            'title'             => ['required', 'string', 'max:255'],
            'meeting_date'      => ['required', 'date'],
            'meeting_time'      => ['nullable', 'date_format:H:i'],
            'meeting_end_time'  => ['nullable', 'date_format:H:i'],
            'agenda'            => ['nullable', 'string', 'max:5000'],
            'location'          => ['nullable', 'string', 'max:255'],
            'leader_name'       => ['nullable', 'string', 'max:255'],
            'notetaker_name'    => ['nullable', 'string', 'max:255'],

            // Surat pengantar (opsional, tapi bila ada harus lengkap sesuai aturan)
            'letter'                   => ['nullable', 'array'],
            'letter.letter_number'     => ['nullable', 'string', 'max:255'],
            'letter.subject'           => ['nullable', 'string', 'max:255'],
            'letter.letter_date'       => ['nullable', 'date'],
            'letter.recipient'         => ['nullable', 'string', 'max:255'],
            'letter.opening_paragraph' => ['nullable', 'string'],
            'letter.signer_name'       => ['nullable', 'string', 'max:255'],
            'letter.signer_position'   => ['nullable', 'string', 'max:255'],
            'letter.signer_rank'       => ['nullable', 'string', 'max:255'],

            // Daftar hadir
            'attendees'                      => ['nullable', 'array'],
            'attendees.*.name'               => ['required_with:attendees', 'string', 'max:255'],
            'attendees.*.agency_or_position' => ['nullable', 'string', 'max:255'],
            'attendees.*.source'             => ['nullable', Rule::enum(AttendeeSource::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required'                    => 'Judul rapat wajib diisi.',
            'meeting_date.required'             => 'Tanggal rapat wajib diisi.',
            'meeting_date.date'                 => 'Format tanggal rapat tidak valid.',
            'meeting_time.date_format'          => 'Format jam harus HH:MM (contoh 09:30).',
            'attendees.*.name.required_with'    => 'Nama peserta wajib diisi.',
            'meeting_end_time.date_format'      => 'Format jam selesai harus HH:MM (contoh 11:00).',
            'agenda.max'                        => 'Agenda maksimal 5000 karakter.',
        ];
    }
}