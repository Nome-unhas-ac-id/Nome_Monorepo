<?php

namespace App\Http\Controllers;

use App\Enums\MemoStatus;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Models\Memo;
use App\Services\MemoExportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ExportController extends Controller
{
    use ApiHelpers;

    /**
     * Data lengkap memo untuk editor di frontend (status apa pun).
     */
    public function preview(Request $request, MemoExportService $export, string $id): JsonResponse
    {
        try {
            $memo = $this->findMemo($request, $id);

            if ($memo === null) {
                return $this->error('Memo tidak ditemukan.', 404);
            }

            return $this->success($export->buildPreview($memo), 'Preview memo berhasil diambil.');
        } catch (Throwable $e) {
            Log::error('ExportController@preview gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengambil preview memo.', 500);
        }
    }

    /**
     * Ekspor memo ke PDF (surat, notulen, daftar hadir).
     */
    public function exportPdf(Request $request, MemoExportService $export, string $id): Response
    {
        try {
            $memo = $this->resolveExportable($request, $id);

            if ($memo instanceof JsonResponse) {
                return $memo;
            }

            $pdf = Pdf::loadView('exports.memo-pdf', ['data' => $export->buildData($memo)])
                ->setPaper('a4', 'portrait');

            return $pdf->download($export->fileName($memo, 'pdf'));
        } catch (Throwable $e) {
            Log::error('ExportController@exportPdf gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal membuat PDF.', 500);
        }
    }

    /**
     * Ekspor memo ke DOCX dengan mengisi placeholder pada template.
     */
    public function exportDocx(Request $request, MemoExportService $export, string $id): Response
    {
        try {
            $memo = $this->resolveExportable($request, $id);

            if ($memo instanceof JsonResponse) {
                return $memo;
            }

            $templatePath = storage_path('app/templates/notulen_template.docx');

            if (! is_file($templatePath)) {
                Log::error('Template DOCX tidak ditemukan', ['path' => $templatePath]);

                return $this->error('Template DOCX belum tersedia di server.', 500);
            }

            $data = $export->buildData($memo);
            $m    = $data['memo'];
            $l    = $data['letter'];

            // Teks dikirim apa adanya, PhpWord yang meng-escape karakter XML (&, <, >)
            Settings::setOutputEscapingEnabled(true);

            $processor = new TemplateProcessor($templatePath);

            $processor->setValues([
                'title'                  => $m['title'],
                'meeting_date'           => $m['meeting_date_label'] ?? '-',
                'meeting_time'           => $m['meeting_time_label'] ?? '-',
                'location'               => $m['location'] ?? '-',
                'leader_name'            => $m['leader_name'] ?? '-',
                'notetaker_name'         => $m['notetaker_name'] ?? '-',
                'agenda'                 => $m['agenda'] ?? '-',
                'letter_number'          => $l['letter_number'] ?? '-',
                'letter_subject'         => $l['subject'] ?? '-',
                'letter_date'            => $l['letter_date_label'] ?? '',
                'letter_recipient'       => $l['recipient'] ?? '-',
                'letter_opening'         => $l['opening_paragraph'] ?? '',
                'letter_signer_name'     => $l['signer_name'] ?? '',
                'letter_signer_position' => $l['signer_position'] ?? '',
                'letter_signer_rank'     => $l['signer_rank'] ?? '',
            ]);

            // Ringkasan: judul dicetak tebal, tiap blok dipisah baris
            $blocks = $export->htmlToBlocks($memo->summary_text);

            if ($blocks === []) {
                $processor->setValue('summary', '-');
            } else {
                $run = new TextRun();

                foreach ($blocks as $i => $block) {
                    if ($i > 0) {
                        $run->addTextBreak();
                    }

                    $run->addText($block['text'], $block['type'] === 'heading' ? ['bold' => true] : []);
                }

                $processor->setComplexBlock('summary', $run);
            }

            // Daftar hadir: gandakan baris tabel
            $rows = array_map(fn (array $a): array => [
                'attendee_no'     => (string) $a['no'],
                'attendee_name'   => $a['name'],
                'attendee_agency' => $a['agency_or_position'] ?? '-',
            ], $data['attendees']);

            if ($rows === []) {
                $rows = [['attendee_no' => '-', 'attendee_name' => '-', 'attendee_agency' => '-']];
            }

            $processor->cloneRowAndSetValues('attendee_name', $rows);

            $tmp = tempnam(sys_get_temp_dir(), 'notulen_');
            $processor->saveAs($tmp);

            return response()->download(
                $tmp,
                $export->fileName($memo, 'docx'),
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
            )->deleteFileAfterSend(true);
        } catch (Throwable $e) {
            Log::error('ExportController@exportDocx gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal membuat DOCX.', 500);
        }
    }

    /**
     * Ekspor memo ke Markdown.
     */
    public function exportMarkdown(Request $request, MemoExportService $export, string $id): Response
    {
        return $this->downloadAsText($request, $export, $id, 'md');
    }

    /**
     * Ekspor memo ke teks biasa.
     */
    public function exportPlainText(Request $request, MemoExportService $export, string $id): Response
    {
        return $this->downloadAsText($request, $export, $id, 'txt');
    }

    /**
     * Susun dan kirim berkas teks (md atau txt) untuk memo yang sudah selesai.
     */
    private function downloadAsText(Request $request, MemoExportService $export, string $id, string $format): Response
    {
        try {
            $memo = $this->resolveExportable($request, $id);

            if ($memo instanceof JsonResponse) {
                return $memo;
            }

            $content = $format === 'md' ? $export->toMarkdown($memo) : $export->toPlainText($memo);
            $mime    = $format === 'md' ? 'text/markdown' : 'text/plain';

            return response($content, 200, [
                'Content-Type'        => "{$mime}; charset=UTF-8",
                'Content-Disposition' => 'attachment; filename="'.$export->fileName($memo, $format).'"',
            ]);
        } catch (Throwable $e) {
            Log::error("ExportController download {$format} gagal", ['error' => $e->getMessage()]);

            return $this->error('Gagal membuat berkas.', 500);
        }
    }

    /**
     * Memo harus ada, milik pengguna, dan berstatus completed.
     */
    private function resolveExportable(Request $request, string $id): Memo|JsonResponse
    {
        $memo = $this->findMemo($request, $id);

        if ($memo === null) {
            return $this->error('Memo tidak ditemukan.', 404);
        }

        if ($memo->status !== MemoStatus::Completed) {
            return $this->error('Memo belum selesai diproses, belum dapat diekspor.', 409);
        }

        return $memo;
    }
}