<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class MemoCrudTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return array_merge([
            'title'          => 'Rapat Koordinasi Inovasi',
            'meeting_date'   => '2026-11-10',
            'meeting_time'   => '09:30',
            'location'       => 'Ruang Rapat Brida',
            'leader_name'    => 'Dr. Andi',
            'notetaker_name' => 'Siti',
            'letter'         => [
                'letter_number' => '005/123',
                'subject'       => 'Undangan Rapat',
                'letter_date'   => '2026-11-05',
                'recipient'     => 'Kepala Dinas',
                'signer_name'   => 'Dr. Andi',
            ],
            'attendees'      => [
                ['name' => 'Budi Santoso', 'agency_or_position' => 'Dinas Kominfo'],
                ['name' => 'Rina Wulandari', 'agency_or_position' => 'Bappeda', 'source' => 'sigap_sync'],
            ],
        ], $override);
    }

    public function test_membuat_memo_lengkap_dengan_surat_dan_peserta(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/memos', $this->payload())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.title', 'Rapat Koordinasi Inovasi')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.letter.letter_number', '005/123')
            ->assertJsonCount(2, 'data.attendees');

        $this->assertDatabaseHas('memos', ['title' => 'Rapat Koordinasi Inovasi', 'user_id' => $user->id, 'status' => 'draft']);
        $this->assertDatabaseHas('memo_attendees', ['name' => 'Budi Santoso', 'source' => 'manual']);
        $this->assertDatabaseHas('memo_attendees', ['name' => 'Rina Wulandari', 'source' => 'sigap_sync']);
    }

    public function test_user_id_dan_status_tidak_bisa_dipalsukan_lewat_request(): void
    {
        $user  = $this->makeUser();
        $other = $this->makeUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/memos', $this->payload(['user_id' => $other->id, 'status' => 'completed']))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');

        $this->assertDatabaseHas('memos', ['user_id' => $user->id, 'status' => 'draft']);
        $this->assertDatabaseMissing('memos', ['user_id' => $other->id]);
    }

    public function test_membuat_memo_tanpa_judul_dan_tanggal_gagal_validasi(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/memos', [])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['title', 'meeting_date']);
    }

    public function test_format_jam_harus_hh_mm(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/memos', $this->payload(['meeting_time' => '9.30']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['meeting_time']);
    }

    public function test_semua_endpoint_memo_butuh_login(): void
    {
        $this->getJson('/api/memos')->assertUnauthorized();
        $this->postJson('/api/memos', $this->payload())->assertUnauthorized();
    }

    public function test_daftar_memo_operator_hanya_miliknya_sedangkan_admin_melihat_semua(): void
    {
        $a     = $this->makeUser();
        $b     = $this->makeUser();
        $admin = $this->makeUser('admin');

        foreach (range(1, 3) as $i) {
            $this->makeMemo($a, ['title' => "Milik A {$i}"]);
        }
        foreach (range(1, 2) as $i) {
            $this->makeMemo($b, ['title' => "Milik B {$i}"]);
        }

        Sanctum::actingAs($a);
        $this->getJson('/api/memos')->assertOk()->assertJsonPath('data.meta.total', 3);

        Sanctum::actingAs($admin);
        $this->getJson('/api/memos')->assertOk()->assertJsonPath('data.meta.total', 5);
    }

    public function test_daftar_memo_tidak_menyertakan_kolom_besar(): void
    {
        $user = $this->makeUser();
        $this->makeMemo($user, ['summary_text' => '<p>panjang</p>']);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos')
            ->assertOk()
            ->assertJsonMissingPath('data.items.0.summary_text')
            ->assertJsonMissingPath('data.items.0.ai_raw_json');
    }

    public function test_pencarian_berdasarkan_judul(): void
    {
        $user = $this->makeUser();
        $this->makeMemo($user, ['title' => 'Rapat Inovasi Daerah']);
        $this->makeMemo($user, ['title' => 'Rapat Anggaran']);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos?search=Inovasi')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.title', 'Rapat Inovasi Daerah');
    }

    public function test_filter_rentang_tanggal(): void
    {
        $user = $this->makeUser();
        $this->makeMemo($user, ['meeting_date' => '2026-10-01']);
        $this->makeMemo($user, ['meeting_date' => '2026-11-10']);
        $this->makeMemo($user, ['meeting_date' => '2026-12-01']);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.meeting_date', '2026-11-10');
    }

    public function test_filter_status(): void
    {
        $user = $this->makeUser();
        $this->makeMemo($user, ['status' => MemoStatus::Draft]);
        $this->makeMemo($user, ['status' => MemoStatus::Completed]);
        Sanctum::actingAs($user);

        $this->getJson('/api/memos?status=completed')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.status', 'completed');
    }

    public function test_pagination(): void
    {
        $user = $this->makeUser();
        foreach (range(1, 5) as $i) {
            $this->makeMemo($user, ['title' => "Rapat {$i}"]);
        }
        Sanctum::actingAs($user);

        $this->getJson('/api/memos?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.meta.total', 5)
            ->assertJsonPath('data.meta.last_page', 3);
    }

    public function test_filter_tidak_valid_ditolak(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/memos?date_from=2026-11-10&date_to=2026-11-01')->assertUnprocessable();
        $this->getJson('/api/memos?status=bukan-status')->assertUnprocessable();
        $this->getJson('/api/memos?per_page=100')->assertUnprocessable();
    }

    public function test_detail_memo_milik_sendiri(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/memos', $this->payload())->json('data.id');

        $this->getJson("/api/memos/{$id}")
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.letter.subject', 'Undangan Rapat')
            ->assertJsonCount(2, 'data.attendees');
    }

    public function test_memo_milik_orang_lain_tidak_ditemukan_kecuali_oleh_admin(): void
    {
        $owner = $this->makeUser();
        $memo  = $this->makeMemo($owner);

        Sanctum::actingAs($this->makeUser());
        $this->getJson("/api/memos/{$memo->id}")->assertNotFound();
        $this->putJson("/api/memos/{$memo->id}", ['title' => 'Dibajak'])->assertNotFound();
        $this->deleteJson("/api/memos/{$memo->id}")->assertNotFound();

        Sanctum::actingAs($this->makeUser('admin'));
        $this->getJson("/api/memos/{$memo->id}")->assertOk();
    }

    public function test_id_yang_bukan_uuid_dianggap_tidak_ditemukan(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/memos/bukan-uuid')
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_update_sebagian_hanya_mengubah_field_yang_dikirim(): void
    {
        Sanctum::actingAs($this->makeUser());
        $id = $this->postJson('/api/memos', $this->payload())->json('data.id');

        $this->putJson("/api/memos/{$id}", ['title' => 'Judul Baru'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Judul Baru')
            ->assertJsonPath('data.leader_name', 'Dr. Andi')
            ->assertJsonCount(2, 'data.attendees');
    }

    public function test_update_peserta_menggantikan_seluruh_daftar_lama(): void
    {
        Sanctum::actingAs($this->makeUser());
        $id = $this->postJson('/api/memos', $this->payload())->json('data.id');

        $this->putJson("/api/memos/{$id}", ['attendees' => [['name' => 'Peserta Baru']]])
            ->assertOk()
            ->assertJsonCount(1, 'data.attendees')
            ->assertJsonPath('data.attendees.0.name', 'Peserta Baru');

        $this->assertDatabaseCount('memo_attendees', 1);
    }

    public function test_update_letter_null_menghapus_surat(): void
    {
        Sanctum::actingAs($this->makeUser());
        $id = $this->postJson('/api/memos', $this->payload())->json('data.id');

        $this->putJson("/api/memos/{$id}", ['letter' => null])->assertOk();

        $this->assertDatabaseCount('memo_letters', 0);
    }

    public function test_update_ringkasan_hasil_edit_operator(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->putJson("/api/memos/{$memo->id}", ['summary_text' => '<p>Hasil koreksi</p>'])->assertOk();

        $this->assertDatabaseHas('memos', ['id' => $memo->id, 'summary_text' => '<p>Hasil koreksi</p>']);
    }

    public function test_update_dengan_data_tidak_valid_ditolak(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->putJson("/api/memos/{$memo->id}", ['title' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title']);
    }

    public function test_hapus_memo_beserta_data_turunan_dan_sisa_audio(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('audio/sisa.mp3', 'x');

        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/memos', $this->payload())->json('data.id');

        $memo = \App\Models\Memo::findOrFail($id);
        $this->makeAudioJob($memo, ['audio_path' => 'audio/sisa.mp3']);

        $this->deleteJson("/api/memos/{$id}")->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseMissing('memos', ['id' => $id]);
        $this->assertDatabaseCount('memo_attendees', 0);
        $this->assertDatabaseCount('memo_letters', 0);
        $this->assertDatabaseCount('audio_jobs', 0);
        Storage::disk('local')->assertMissing('audio/sisa.mp3');
    }
}