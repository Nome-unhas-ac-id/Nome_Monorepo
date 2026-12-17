<?php

namespace App\Models;

use App\Enums\AudioJobStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AudioJob extends Model
{
    /** @var list<string> */
    protected $fillable = ['memo_id', 'job_id', 'audio_path', 'file_size', 'duration', 'status'];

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