<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoLetter extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'memo_id', 'letter_number', 'subject', 'letter_date', 'recipient',
        'opening_paragraph', 'signer_name', 'signer_position', 'signer_rank',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['letter_date' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<Memo, MemoLetter> */
    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }
}