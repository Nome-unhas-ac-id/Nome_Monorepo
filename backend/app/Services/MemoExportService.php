<?php

namespace App\Services;

use App\Enums\MemoStatus;
use App\Models\Memo;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;

/**
 * Menyusun data memo untuk preview, PDF, dan DOCX.
 */
class MemoExportService
{
    /** Tag HTML yang diizinkan pada ringkasan. */
    private const ALLOWED_TAGS = '<h1><h2><h3><h4><h5><h6><p><br><ul><ol><li><strong><b><em><i><u><blockquote><hr><table><thead><tbody><tr><th><td>';

    /**
     * Data lengkap memo untuk dokumen ekspor.
     *
     * @return array<string, mixed>
     */
    public function buildData(Memo $memo): array
    {
        $memo->loadMissing(['letter', 'attendees']);

        $letter = $memo->letter;

        return [
            'memo' => [
                'id'                 => $memo->id,
                'title'              => $memo->title,
                'meeting_date'       => $memo->meeting_date?->format('Y-m-d'),
                'meeting_date_label' => $this->formatDate($memo->meeting_date),
                'meeting_time'       => $memo->meeting_time ? substr((string) $memo->meeting_time, 0, 5) : null,
                'meeting_time_label' => $memo->meeting_time ? substr((string) $memo->meeting_time, 0, 5).' WITA' : null,
                'location'           => $memo->location,
                'leader_name'        => $memo->leader_name,
                'notetaker_name'     => $memo->notetaker_name,
                'status'             => $memo->status->value,
            ],
            'letter' => $letter === null ? null : [
                'letter_number'      => $letter->letter_number,
                'subject'            => $letter->subject,
                'letter_date'        => $letter->letter_date?->format('Y-m-d'),
                'letter_date_label'  => $this->formatDate($letter->letter_date),
                'recipient'          => $letter->recipient,
                'opening_paragraph'  => $letter->opening_paragraph,
                'signer_name'        => $letter->signer_name,
                'signer_position'    => $letter->signer_position,
                'signer_rank'        => $letter->signer_rank,
            ],
            'attendees' => $memo->attendees
                ->sortBy('id')
                ->values()
                ->map(fn ($a, int $i): array => [
                    'no'                 => $i + 1,
                    'name'               => $a->name,
                    'agency_or_position' => $a->agency_or_position,
                    'source'             => $a->source->value,
                ])
                ->all(),
            'summary_html' => $this->sanitizeHtml($memo->summary_text),
        ];
    }

    /**
     * Payload untuk editor di frontend.
     *
     * @return array<string, mixed>
     */
    public function buildPreview(Memo $memo): array
    {
        $data = $this->buildData($memo);

        $data['memo']['error_message'] = $memo->error_message;
        $data['transcript']            = data_get($memo->ai_raw_json, 'transcript');
        $data['can_export']            = $memo->status === MemoStatus::Completed;

        return $data;
    }

    /**
     * Buang tag dan atribut yang tidak diizinkan dari HTML ringkasan.
     */
    public function sanitizeHtml(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $clean = strip_tags($html, self::ALLOWED_TAGS);

        // Hapus semua atribut (style, onclick, src, href, dst.) dari tag yang tersisa
        $clean = preg_replace('/<([a-z][a-z0-9]*)\b[^>]*>/i', '<$1>', $clean) ?? '';

        return trim($clean);
    }

    /**
     * Ubah HTML ringkasan menjadi blok teks sederhana (untuk DOCX).
     *
     * @return array<int, array{type: string, text: string}> type: heading | paragraph | bullet
     */
    public function htmlToBlocks(?string $html): array
    {
        $html = $this->sanitizeHtml($html);

        if ($html === '') {
            return [];
        }

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $root = $dom->getElementsByTagName('div')->item(0);

        $blocks = [];

        if ($root !== null) {
            $this->collectBlocks($root, $blocks);
        }

        return $blocks;
    }

    /**
     * Nama berkas unduhan.
     */
    public function fileName(Memo $memo, string $extension): string
    {
        $slug = Str::limit(Str::slug($memo->title), 60, '');
        $slug = $slug !== '' ? $slug : 'rapat';
        $date = $memo->meeting_date?->format('Ymd') ?? now()->format('Ymd');

        return "Notulen-{$slug}-{$date}.{$extension}";
    }

    /**
     * @param  array<int, array{type: string, text: string}>  $blocks
     */
    private function collectBlocks(DOMNode $node, array &$blocks): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text = $this->clean($child->textContent);
                if ($text !== '') {
                    $blocks[] = ['type' => 'paragraph', 'text' => $text];
                }

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (preg_match('/^h[1-6]$/', $tag) === 1) {
                $text = $this->clean($child->textContent);
                if ($text !== '') {
                    $blocks[] = ['type' => 'heading', 'text' => $text];
                }
            } elseif ($tag === 'ul' || $tag === 'ol') {
                $number = 1;
                foreach ($child->childNodes as $li) {
                    if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') {
                        $text = $this->clean($li->textContent);
                        if ($text !== '') {
                            $prefix   = $tag === 'ol' ? ($number++).'. ' : '• ';
                            $blocks[] = ['type' => 'bullet', 'text' => $prefix.$text];
                        }
                    }
                }
            } elseif ($tag === 'p') {
                $text = $this->clean($child->textContent);
                if ($text !== '') {
                    $blocks[] = ['type' => 'paragraph', 'text' => $text];
                }
            } elseif ($tag !== 'br' && $tag !== 'hr') {
                $this->collectBlocks($child, $blocks);
            }
        }
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function formatDate(?CarbonInterface $date): ?string
    {
        return $date?->copy()->locale('id')->translatedFormat('l, d F Y');
    }
}