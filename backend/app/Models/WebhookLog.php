<?php

namespace App\Models;

use App\Enums\WebhookLogStatus;
use Illuminate\Database\Eloquent\Model;

class WebhookLog extends Model
{
    /** @var list<string> */
    protected $fillable = ['payload', 'signature', 'ip_address', 'status'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => WebhookLogStatus::class,
        ];
    }
}