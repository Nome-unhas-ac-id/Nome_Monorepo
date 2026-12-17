<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserRole $role
 */
class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'password', 'role'];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    /**
     * @return HasMany<Memo>
     */
    public function memos(): HasMany
    {
        return $this->hasMany(Memo::class);
    }

    /**
     * @return HasMany<UserAiKey>
     */
    public function aiKeys(): HasMany
    {
        return $this->hasMany(UserAiKey::class);
    }

    /**
     * API key AI pengguna untuk diteruskan ke layanan AI: [provider => key].
     *
     * @return array<string, string>
     */
    public function aiKeyMap(): array
    {
        return $this->aiKeys()->get()
            ->filter(fn (UserAiKey $key) => isset(UserAiKey::PROVIDERS[$key->provider]))
            ->mapWithKeys(fn (UserAiKey $key) => [$key->provider => $key->api_key])
            ->all();
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }
}