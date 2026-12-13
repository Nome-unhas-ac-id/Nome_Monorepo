<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Services\MemoExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class MemoScheduleTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return array_merge([
            'title'            => 'Rapat Koordinasi',
            'meeting_date'     => '2026-11-10',
            'meeting_time'     => '09:30',
            'meeting_end_time' => '11:00',
            'agenda'           => "1. Pembukaan\n2. Pembahasan\n3. Penutup",
        ], $override);
    }

    public function test_membuat_memo_dengan_jam_selesai_dan_agenda(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/memos', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.agenda', "1. Pembukaan\n2. Pembahasan\n3. Penutup")
            ->json('data.id');

        $memo = \App\Models\Memo::findOrFail($id);
        $this->assertSame('11:00', substr((string) $memo->meeting_end_time, 0, 5));
        $this->assertSame("1. Pembukaan\n2. Pembahasan\n3. Penutup", $memo->agenda);
    }

    public function test_kedua_field_bersifat_opsional(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/memos', ['title' => 'Rapat', 'meeting_date' => '2026-11-10'])->assertCreated();
    }

    public function test_format_jam_selesai_dan_panjang_agenda_divalidasi(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/memos', $this->payload(['meeting_end_time' => '11.00']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['meeting_end_time']);

        $this->postJson('/api/memos', $this->payload(['agenda' => str_repeat('a', 5001)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['agenda']);

        $this->assertDatabaseCount('memos', 0);
    }

    public function test_jam_selesai_tidak_boleh_sama_atau_lebih_awal_dari_jam_mulai(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/memos', $this->payload(['meeting_end_time' => '09:00']))
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['meeting_end_time']);

        $this->postJson('/api/memos', $this->payload(['meeting_end_time' => '09:30']))
            ->assertUnprocessable();

        $this->assertDatabaseCount('memos', 0);
    }

    public function test_jam_selesai_tanpa_jam_mulai_diperbolehkan(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/memos', $this->payload(['meeting_time' => null]))->assertCreated();
    }

    public function test_update_membandingkan_dengan_jam_mulai_yang_tersimpan(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['meeting_time' => '09:30']);
        Sanctum::actingAs($user);

        // Hanya mengirim jam selesai, tetapi lebih awal dari jam mulai yang tersimpan
        $this->putJson("/api/memos/{$memo->id}", ['meeting_end_time' => '08:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['meeting_end_time']);

        $this->putJson("/api/memos/{$memo->id}", ['meeting_end_time' => '12:00'])->assertOk();

        // Memajukan jam mulai melewati jam selesai yang tersimpan
        $this->putJson("/api/memos/{$memo->id}", ['meeting_time' => '13:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['meeting_end_time']);

        // Mengubah keduanya sekaligus
        $this->putJson("/api/memos/{$memo->id}", ['meeting_time' => '13:00', 'meeting_end_time' => '15:00'])->assertOk();
    }

    public function test_update_agenda_dan_menghapusnya_dengan_null(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['agenda' => 'Lama']);
        Sanctum::actingAs($user);

        $this->putJson("/api/memos/{$memo->id}", ['agenda' => 'Baru'])->assertOk();
        $this->assertSame('Baru', $memo->fresh()->agenda);

        $this->putJson("/api/memos/{$memo->id}", ['agenda' => null])->assertOk();
        $this->assertNull($memo->fresh()->agenda);
    }

    public function test_preview_menampilkan_rentang_jam_dan_agenda(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['meeting_time' => '09:30', 'meeting_end_time' => '11:00', 'agenda' => 'Agenda A']);
        Sanctum::actingAs($user);

        $this->getJson("/api/memos/{$memo->id}/preview")
            ->assertOk()
            ->assertJsonPath('data.memo.meeting_time_label', '09:30 - 11:00 WITA')
            ->assertJsonPath('data.memo.meeting_end_time', '11:00')
            ->assertJsonPath('data.memo.agenda', 'Agenda A');
    }

    public function test_label_waktu_untuk_kombinasi_yang_berbeda(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $cases = [
            ['meeting_time' => '09:30', 'meeting_end_time' => null, 'label' => '09:30 WITA'],
            ['meeting_time' => null, 'meeting_end_time' => '11:00', 'label' => 's.d. 11:00 WITA'],
            ['meeting_time' => null, 'meeting_end_time' => null, 'label' => null],
        ];

        foreach ($cases as $case) {
            $memo = $this->makeMemo($user, [
                'meeting_time'     => $case['meeting_time'],
                'meeting_end_time' => $case['meeting_end_time'],
            ]);

            $this->getJson("/api/memos/{$memo->id}/preview")
                ->assertOk()
                ->assertJsonPath('data.memo.meeting_time_label', $case['label']);
        }
    }

    public function test_tampilan_pdf_memuat_rentang_jam_dan_agenda_dengan_aman(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, [
            'meeting_time'     => '09:30',
            'meeting_end_time' => '11:00',
            'agenda'           => "1. Pembukaan\n2. Pembahasan <script>alert(1)</script>",
            'status'           => MemoStatus::Completed,
        ]);

        $html = view('exports.memo-pdf', ['data' => app(MemoExportService::class)->buildData($memo)])->render();

        $this->assertStringContainsString('09:30 - 11:00 WITA', $html);
        $this->assertStringContainsString('Agenda Pembahasan', $html);
        $this->assertStringContainsString('2. Pembahasan', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_tampilan_pdf_tanpa_agenda_tidak_menampilkan_bagian_agenda(): void
    {
        $memo = $this->makeMemo($this->makeUser(), ['status' => MemoStatus::Completed]);

        $html = view('exports.memo-pdf', ['data' => app(MemoExportService::class)->buildData($memo)])->render();

        $this->assertStringNotContainsString('Agenda Pembahasan', $html);
    }

    public function test_ekspor_pdf_dan_docx_tetap_berhasil_dengan_agenda(): void
    {
        if (! is_file(storage_path('app/templates/notulen_template.docx'))) {
            Artisan::call('export:make-docx-template');
        }

        $user = $this->makeUser();
        $memo = $this->makeMemo($user, [
            'meeting_time'     => '09:30',
            'meeting_end_time' => '11:00',
            'agenda'           => "1. Pembukaan\n2. Penutup",
            'summary_text'     => '<p>Ringkasan</p>',
            'status'           => MemoStatus::Completed,
        ]);
        Sanctum::actingAs($user);

        $pdf = $this->get("/api/memos/{$memo->id}/export/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->get("/api/memos/{$memo->id}/export/docx")->assertOk();
    }
}