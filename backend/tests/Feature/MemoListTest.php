<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class MemoListTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    public function test_daftar_memuat_nomor_surat_jumlah_peserta_dan_cuplikan(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, [
            'summary_text' => '<h2>Ringkasan</h2><p>Poin pertama &amp; kedua</p>',
        ]);
        $memo->letter()->create(['letter_number' => '005/123/Brida']);
        $memo->attendees()->createMany([['name' => 'Budi'], ['name' => 'Rina'], ['name' => 'Ahmad']]);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos')
            ->assertOk()
            ->assertJsonPath('data.items.0.letter_number', '005/123/Brida')
            ->assertJsonPath('data.items.0.attendees_count', 3)
            ->assertJsonPath('data.items.0.summary_excerpt', 'Ringkasan Poin pertama & kedua')
            ->assertJsonMissingPath('data.items.0.summary_text')
            ->assertJsonMissingPath('data.items.0.ai_raw_json')
            ->assertJsonMissingPath('data.items.0.letter');
    }

    public function test_memo_tanpa_surat_peserta_dan_ringkasan(): void
    {
        $user = $this->makeUser();
        $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos')
            ->assertOk()
            ->assertJsonPath('data.items.0.letter_number', null)
            ->assertJsonPath('data.items.0.attendees_count', 0)
            ->assertJsonPath('data.items.0.summary_excerpt', null);
    }

    public function test_cuplikan_dipotong_pada_160_karakter(): void
    {
        $user = $this->makeUser();
        $this->makeMemo($user, ['summary_text' => '<p>'.str_repeat('kata ', 200).'</p>']);
        Sanctum::actingAs($user);

        $excerpt = $this->getJson('/api/memos')->assertOk()->json('data.items.0.summary_excerpt');

        $this->assertLessThanOrEqual(163, mb_strlen($excerpt));
        $this->assertStringEndsWith('...', $excerpt);
    }

    public function test_pencarian_dan_pagination_tetap_jalan_dengan_hitungan_peserta(): void
    {
        $user = $this->makeUser();
        $a    = $this->makeMemo($user, ['title' => 'Rapat Inovasi']);
        $b    = $this->makeMemo($user, ['title' => 'Rapat Anggaran']);
        $a->attendees()->createMany([['name' => 'Budi'], ['name' => 'Rina']]);
        $b->attendees()->create(['name' => 'Ahmad']);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos?search=Inovasi')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.attendees_count', 2);

        $this->getJson('/api/memos?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.meta.total', 2);
    }
}