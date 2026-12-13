<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Models\Memo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class ExportTextTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $override
     */
    private function completedMemo(User $user, array $override = []): Memo
    {
        $memo = $this->makeMemo($user, array_merge([
            'meeting_time'     => '09:30',
            'meeting_end_time' => '11:00',
            'location'         => 'Ruang Rapat Brida',
            'leader_name'      => 'Dr. Andi',
            'notetaker_name'   => 'Siti',
            'agenda'           => "1. Pembukaan\n2. Penutup",
            'summary_text'     => '<h2>Ringkasan</h2><ul><li>Poin pertama</li><li>Poin kedua</li></ul>'
                .'<p>Penutup rapat</p><ol><li>Satu</li><li>Dua</li></ol>',
            'status'           => MemoStatus::Completed,
        ], $override));

        $memo->attendees()->createMany([
            ['name' => 'Budi | Santoso', 'agency_or_position' => 'Dinas Kominfo'],
            ['name' => 'Rina Wulandari'],
        ]);

        return $memo;
    }

    public function test_ekspor_markdown(): void
    {
        $user = $this->makeUser();
        $memo = $this->completedMemo($user);
        Sanctum::actingAs($user);

        $response = $this->get("/api/memos/{$memo->id}/export/md");
        $response->assertOk();

        $this->assertStringContainsString('text/markdown', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Notulen-rapat-koordinasi-20261110.md', $response->headers->get('Content-Disposition'));

        $body = $response->getContent();
        $this->assertStringStartsWith('# Rapat Koordinasi', $body);
        $this->assertStringContainsString('- **Hari/Tanggal:** Selasa, 10 November 2026', $body);
        $this->assertStringContainsString('- **Waktu:** 09:30 - 11:00 WITA', $body);
        $this->assertStringContainsString('- **Tempat:** Ruang Rapat Brida', $body);
        $this->assertStringContainsString('## Agenda Pembahasan', $body);
        $this->assertStringContainsString('1. Pembukaan', $body);
        $this->assertStringContainsString('## Ringkasan Rapat', $body);
        $this->assertStringContainsString('### Ringkasan', $body);
        $this->assertStringContainsString("- Poin pertama\n- Poin kedua", $body);
        $this->assertStringContainsString("1. Satu\n2. Dua", $body);
        $this->assertStringContainsString('| 1 | Budi \| Santoso | Dinas Kominfo |', $body);
        $this->assertStringContainsString('| 2 | Rina Wulandari | - |', $body);
    }

    public function test_ekspor_teks_biasa(): void
    {
        $user = $this->makeUser();
        $memo = $this->completedMemo($user);
        Sanctum::actingAs($user);

        $response = $this->get("/api/memos/{$memo->id}/export/txt");
        $response->assertOk();

        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Notulen-rapat-koordinasi-20261110.txt', $response->headers->get('Content-Disposition'));

        $body = $response->getContent();
        $this->assertStringStartsWith('NOTULEN RAPAT', $body);
        $this->assertStringContainsString(str_pad('Waktu', 16).': 09:30 - 11:00 WITA', $body);
        $this->assertStringContainsString('AGENDA PEMBAHASAN', $body);
        $this->assertStringContainsString('RINGKASAN RAPAT', $body);
        $this->assertStringContainsString("- Poin pertama\n- Poin kedua", $body);
        $this->assertStringContainsString('DAFTAR HADIR', $body);
        $this->assertStringContainsString('1. Budi | Santoso (Dinas Kominfo)', $body);
        $this->assertStringContainsString("2. Rina Wulandari\n", $body);
    }

    public function test_memo_kosong_menampilkan_keterangan_belum_ada(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['status' => MemoStatus::Completed]);
        Sanctum::actingAs($user);

        $md = $this->get("/api/memos/{$memo->id}/export/md")->assertOk()->getContent();
        $this->assertStringContainsString('*Belum ada ringkasan.*', $md);
        $this->assertStringContainsString('*Belum ada peserta.*', $md);
        $this->assertStringNotContainsString('Agenda Pembahasan', $md);

        $txt = $this->get("/api/memos/{$memo->id}/export/txt")->assertOk()->getContent();
        $this->assertStringContainsString('Belum ada ringkasan.', $txt);
        $this->assertStringContainsString('Belum ada peserta.', $txt);
        $this->assertStringNotContainsString('AGENDA PEMBAHASAN', $txt);
    }

    public function test_tag_berbahaya_pada_ringkasan_tidak_terbawa(): void
    {
        $user = $this->makeUser();
        $memo = $this->completedMemo($user, ['summary_text' => '<script>alert(1)</script><p onclick="x()">Aman</p>']);
        Sanctum::actingAs($user);

        foreach (['md', 'txt'] as $format) {
            $body = $this->get("/api/memos/{$memo->id}/export/{$format}")->assertOk()->getContent();

            $this->assertStringContainsString('Aman', $body);
            $this->assertStringNotContainsString('<script', $body);
            $this->assertStringNotContainsString('onclick', $body);
        }
    }

    public function test_ditolak_bila_memo_belum_selesai(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['status' => MemoStatus::Processing]);
        Sanctum::actingAs($user);

        foreach (['md', 'txt'] as $format) {
            $this->get("/api/memos/{$memo->id}/export/{$format}")
                ->assertStatus(409)
                ->assertJsonPath('success', false);
        }
    }

    public function test_memo_orang_lain_tidak_ditemukan_dan_butuh_login(): void
    {
        $memo = $this->completedMemo($this->makeUser());

        foreach (['md', 'txt'] as $format) {
            $this->get("/api/memos/{$memo->id}/export/{$format}")->assertUnauthorized();
        }

        Sanctum::actingAs($this->makeUser());

        foreach (['md', 'txt'] as $format) {
            $this->get("/api/memos/{$memo->id}/export/{$format}")->assertNotFound();
        }
    }
}