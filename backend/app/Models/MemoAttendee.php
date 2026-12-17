<?php

namespace App\Models;

use App\Enums\AttendeeSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoAttendee extends Model
{
    /** @var list<string> */
    protected $fillable = ['memo_id', 'name', 'agency_or_position', 'source'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source' => AttendeeSource::class];
    }

    /** @return BelongsTo<Memo, MemoAttendee> */
    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }
}