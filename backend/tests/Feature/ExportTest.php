<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Models\Memo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;
use ZipArchive;

class ExportTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeCompletedMemo(User $user, array $attributes = []): Memo
    {
        $memo = $this->makeMemo($user, array_merge([
            'title'          => 'Rapat Koordinasi',
            'meeting_date'   => '2026-11-10',
            'meeting_time'   => '09:30',
            'location'       => 'Ruang Rapat Brida',
            'leader_name'    => 'Dr. Andi',
            'notetaker_name' => 'Siti',
            'summary_text'   => '<h2>Ringkasan</h2><ul><li>Poin pertama</li><li>Poin kedua</li></ul>',
            'status'         => MemoStatus::Completed,
        ], $attributes));

        $memo->letter()->create([
            'letter_number'   => '005/123',
            'subject'         => 'Undangan Rapat',
            'letter_date'     => '2026-11-05',
            'recipient'       => 'Kepala Dinas',
            'signer_name'     => 'Dr. Andi',
            'signer_position' => 'Kepala Brida',
        ]);

        $memo->attendees()->createMany([
            ['name' => 'Budi Santoso', 'agency_or_position' => 'Dinas Kominfo'],
            ['name' => 'Rina Wulandari', 'agency_or_position' => 'Bappeda'],
        ]);

        return $memo;
    }

    /**
     * Buat template DOCX bila belum ada (template yang sudah ada tidak ditimpa).
     */
    private function ensureDocxTemplate(): void
    {
        if (! is_file(storage_path('app/templates/notulen_template.docx'))) {
            Artisan::call('export:make-docx-template');
        }
    }

    public function test_preview_memo_selesai(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeCompletedMemo($user);
        Sanctum::actingAs($user);

        $this->getJson("/api/memos/{$memo->id}/preview")
            ->assertOk()
            ->assertJsonPath('data.can_export', true)
            ->assertJsonPath('data.memo.meeting_date_label', 'Selasa, 10 November 2026')
            ->assertJsonPath('data.memo.meeting_time_label', '09:30 WITA')
            ->assertJsonPath('data.letter.letter_number', '005/123')
            ->assertJsonCount(2, 'data.attendees')
            ->assertJsonPath('data.attendees.0.no', 1);
    }

    public function test_preview_memo_draft_tetap_bisa_tetapi_tidak_bisa_diekspor(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->getJson("/api/memos/{$memo->id}/preview")
            ->assertOk()
            ->assertJsonPath('data.can_export', false)
            ->assertJsonPath('data.summary_html', '');
    }

    public function test_preview_membersihkan_html_berbahaya_dari_ringkasan(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeCompletedMemo($user, [
            'summary_text' => '<p onclick="x()">Halo</p><script>alert(1)</script>',
        ]);
        Sanctum::actingAs($user);

        $html = $this->getJson("/api/memos/{$memo->id}/preview")->json('data.summary_html');

        $this->assertStringContainsString('<p>Halo</p>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
    }

    public function test_export_pdf_menghasilkan_berkas_pdf(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeCompletedMemo($user, ['title' => 'Rapat A & B']);
        Sanctum::actingAs($user);

        $response = $this->get("/api/memos/{$memo->id}/export/pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Notulen-rapat-a-b-20261110.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_export_docx_mengisi_placeholder_dengan_benar(): void
    {
        $this->ensureDocxTemplate();

        $user = $this->makeUser();
        $memo = $this->makeCompletedMemo($user, ['title' => 'Rapat A & B']);
        Sanctum::actingAs($user);

        $response = $this->get("/api/memos/{$memo->id}/export/docx");
        $response->assertOk();

        $path = $response->baseResponse->getFile()->getPathname();
        $zip  = new ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'Berkas DOCX tidak bisa dibuka sebagai zip.');
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('Rapat A &amp; B', $xml);
        $this->assertStringNotContainsString('&amp;amp;', $xml);
        $this->assertStringContainsString('Budi Santoso', $xml);
        $this->assertStringContainsString('Rina Wulandari', $xml);
        $this->assertStringContainsString('Poin pertama', $xml);
        $this->assertStringNotContainsString('${', $xml);
    }

    public function test_export_ditolak_bila_memo_belum_selesai(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['status' => MemoStatus::Processing]);
        Sanctum::actingAs($user);

        $this->get("/api/memos/{$memo->id}/export/pdf")
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->get("/api/memos/{$memo->id}/export/docx")->assertStatus(409);
    }

    public function test_memo_orang_lain_tidak_bisa_diakses(): void
    {
        $memo = $this->makeCompletedMemo($this->makeUser());
        Sanctum::actingAs($this->makeUser());

        $this->getJson("/api/memos/{$memo->id}/preview")->assertNotFound();
        $this->get("/api/memos/{$memo->id}/export/pdf")->assertNotFound();
        $this->get("/api/memos/{$memo->id}/export/docx")->assertNotFound();
    }

    public function test_export_butuh_login(): void
    {
        $memo = $this->makeCompletedMemo($this->makeUser());

        $this->getJson("/api/memos/{$memo->id}/preview")->assertUnauthorized();
        $this->get("/api/memos/{$memo->id}/export/pdf")->assertUnauthorized();
    }
}