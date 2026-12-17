<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * API key AI milik pengguna. Nilai key terenkripsi di database dan tidak pernah
 * dikirim kembali ke frontend; yang ditampilkan hanya `hint` (4 karakter terakhir).
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $api_key
 * @property string $hint
 */
class UserAiKey extends Model
{
    /**
     * Provider yang menerima API key pengguna, beserta label dan kegunaannya.
     *
     * @var array<string, array{label: string, kinds: list<string>}>
     */
    public const PROVIDERS = [
        'gemini'     => ['label' => 'Google Gemini', 'kinds' => ['stt', 'llm']],
        'openai'     => ['label' => 'OpenAI', 'kinds' => ['stt', 'llm']],
        'anthropic'  => ['label' => 'Anthropic Claude', 'kinds' => ['llm']],
        'groq'       => ['label' => 'Groq', 'kinds' => ['stt', 'llm']],
        'openrouter' => ['label' => 'OpenRouter', 'kinds' => ['stt', 'llm']],
    ];

    /** @var list<string> */
    protected $fillable = ['user_id', 'provider', 'api_key', 'hint'];

    /** @var list<string> */
    protected $hidden = ['api_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['api_key' => 'encrypted'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Empat karakter terakhir key, untuk ditampilkan sebagai "••••abcd".
     */
    public static function hintFor(string $apiKey): string
    {
        return mb_substr($apiKey, -4);
    }
}
