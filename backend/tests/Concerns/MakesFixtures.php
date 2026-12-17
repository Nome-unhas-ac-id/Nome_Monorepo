<?php

namespace Tests\Concerns;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Models\AudioJob;
use App\Models\Memo;
use App\Models\User;
use Illuminate\Support\Facades\Http;

trait MakesFixtures
{
    /**
     * Konfigurasi Nome untuk tes dan larang request HTTP sungguhan.
     */
    protected function configureNome(): void
    {
        config([
            'services.nome.base_url'         => 'https://nome.test',
            'services.nome.webhook_base_url' => 'https://app.test',
            'services.nome.webhook_secret'   => 'test-secret',
            'services.nome.webhook_token'    => 'test-token',
            'services.nome.timeout'          => 5,
        ]);

        Http::preventStrayRequests();
    }

    protected function makeUser(string $role = 'operator'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeMemo(User $user, array $attributes = []): Memo
    {
        return Memo::create(array_merge([
            'user_id'      => $user->id,
            'title'        => 'Rapat Koordinasi',
            'meeting_date' => '2026-11-10',
            'status'       => MemoStatus::Draft,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeAudioJob(Memo $memo, array $attributes = []): AudioJob
    {
        return AudioJob::create(array_merge([
            'memo_id' => $memo->id,
            'job_id'  => 'job-'.uniqid(),
            'status'  => AudioJobStatus::Processing,
        ], $attributes));
    }
}