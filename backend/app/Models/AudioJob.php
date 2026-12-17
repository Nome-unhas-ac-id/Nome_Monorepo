<?php

namespace App\Models;

use App\Enums\AudioJobStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AudioJob extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'memo_id', 'job_id', 'audio_path', 'file_size', 'duration', 'status',
        'stt_provider', 'stt_model', 'llm_provider', 'llm_model',
    ];

    /** Kolom pilihan AI, juga kunci yang dikirim ke dan diterima dari layanan AI. */
    public const AI_CHOICE_FIELDS = ['stt_provider', 'stt_model', 'llm_provider', 'llm_model'];

    /**
     * Ambil pilihan AI yang terisi dari data apa pun (request, respons atau webhook AI).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function aiChoiceFrom(array $data): array
    {
        $choice = [];
        foreach (self::AI_CHOICE_FIELDS as $field) {
            $value = $data[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $choice[$field] = mb_substr(trim($value), 0, str_ends_with($field, '_model') ? 200 : 50);
            }
        }

        return $choice;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'duration' => 'integer',
            'status' => AudioJobStatus::class,
        ];
    }

    /** @return BelongsTo<Memo, AudioJob> */
    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }
}