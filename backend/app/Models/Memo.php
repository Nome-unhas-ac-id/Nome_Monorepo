<?php

namespace App\Models;

use App\Enums\MemoStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $user_id
 * @property string $title
 * @property Carbon $meeting_date
 * @property string|null $meeting_time
 * @property string|null $location
 * @property string|null $leader_name
 * @property string|null $notetaker_name
 * @property string|null $summary_text
 * @property array<string, mixed>|null $ai_raw_json
 * @property MemoStatus $status
 * @property string|null $error_message
 */
class Memo extends Model
{
    use HasFactory, HasUuids;

    /** @var list<string> */
    protected $fillable = [
        'user_id', 'title', 'meeting_date', 'meeting_time', 'meeting_end_time', 'location',
        'leader_name', 'notetaker_name', 'agenda', 'summary_text', 'ai_raw_json',
        'status', 'error_message',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meeting_date' => 'date:Y-m-d',
            'ai_raw_json' => 'array',
            'status' => MemoStatus::class,
        ];
    }

    /** @return BelongsTo<User, Memo> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasOne<MemoLetter> */
    public function letter(): HasOne
    {
        return $this->hasOne(MemoLetter::class);
    }

    /** @return HasMany<MemoAttendee> */
    public function attendees(): HasMany
    {
        return $this->hasMany(MemoAttendee::class);
    }

    /** @return HasMany<AudioJob> */
    public function audioJobs(): HasMany
    {
        return $this->hasMany(AudioJob::class);
    }

    /** @return HasOne<AudioJob> */
    public function latestAudioJob(): HasOne
    {
        return $this->hasOne(AudioJob::class)->latestOfMany();
    }

    /**
     * Pencarian berdasarkan judul, lokasi, pimpinan, atau notulis.
     *
     * @param Builder<Memo> $query
     */
    public function scopeSearch(Builder $query, ?string $keyword): Builder
    {
        if ($keyword === null || $keyword === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($keyword): void {
            $like = "%{$keyword}%";
            $q->where('title', 'like', $like)
                ->orWhere('location', 'like', $like)
                ->orWhere('leader_name', 'like', $like)
                ->orWhere('notetaker_name', 'like', $like);
        });
    }

    /**
     * Filter rentang tanggal rapat (inklusif).
     *
     * @param Builder<Memo> $query
     */
    public function scopeMeetingBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($from, fn (Builder $q) => $q->whereDate('meeting_date', '>=', $from))
            ->when($to, fn (Builder $q) => $q->whereDate('meeting_date', '<=', $to));
    }
}