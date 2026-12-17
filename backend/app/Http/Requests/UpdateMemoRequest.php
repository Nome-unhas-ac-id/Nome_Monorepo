<?php

namespace App\Http\Requests;

use App\Enums\AttendeeSource;
use Illuminate\Validation\Rule;

class UpdateMemoRequest extends ApiFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Data rapat
            'title'          => ['sometimes', 'required', 'string', 'max:255'],
            'meeting_date'   => ['sometimes', 'required', 'date'],
            'meeting_time'   => ['sometimes', 'nullable', 'date_format:H:i'],
            'meeting_end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'agenda'           => ['sometimes', 'nullable', 'string', 'max:5000'],
            'location'       => ['sometimes', 'nullable', 'string', 'max:255'],
            'leader_name'    => ['sometimes', 'nullable', 'string', 'max:255'],
            'notetaker_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'summary_text'   => ['sometimes', 'nullable', 'string'],

            // Surat pengantar
            'letter'                   => ['sometimes', 'nullable', 'array'],
            'letter.letter_number'     => ['nullable', 'string', 'max:255'],
            'letter.subject'           => ['nullable', 'string', 'max:255'],
            'letter.letter_date'       => ['nullable', 'date'],
            'letter.recipient'         => ['nullable', 'string', 'max:255'],
            'letter.opening_paragraph' => ['nullable', 'string'],
            'letter.signer_name'       => ['nullable', 'string', 'max:255'],
            'letter.signer_position'   => ['nullable', 'string', 'max:255'],
            'letter.signer_rank'       => ['nullable', 'string', 'max:255'],

            // Daftar hadir (bila dikirim, menggantikan seluruh daftar lama)
            'attendees'                      => ['sometimes', 'nullable', 'array'],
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
            'title.required'               => 'Judul rapat tidak boleh kosong.',
            'meeting_date.required'        => 'Tanggal rapat tidak boleh kosong.',
            'meeting_date.date'            => 'Format tanggal rapat tidak valid.',
            'meeting_time.date_format'     => 'Format jam harus HH:MM (contoh 09:30).',
            'attendees.*.name.required_with' => 'Nama peserta wajib diisi.',
        ];
    }
}