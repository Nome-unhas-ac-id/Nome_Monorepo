<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Throwable;

class GenerateDocxTemplate extends Command
{
    protected $signature = 'export:make-docx-template {--force : Timpa template yang sudah ada}';

    protected $description = 'Membuat template DOCX notulen berisi placeholder untuk TemplateProcessor';

    public function handle(): int
    {
        $path = storage_path('app/templates/notulen_template.docx');

        if (is_file($path) && ! $this->option('force')) {
            $this->warn("Template sudah ada: {$path}");
            $this->line('Gunakan --force untuk menimpa.');

            return self::FAILURE;
        }

        try {
            File::ensureDirectoryExists(dirname($path));

            $phpWord = new PhpWord();
            $phpWord->setDefaultFontName('Times New Roman');
            $phpWord->setDefaultFontSize(12);

            $section = $phpWord->addSection([
                'marginTop'    => 1418,
                'marginBottom' => 1418,
                'marginLeft'   => 1701,
                'marginRight'  => 1418,
            ]);

            // ---------- Surat pengantar ----------
            $section->addText('${letter_date}', [], ['alignment' => 'right']);
            $section->addTextBreak();

            $letterTable = $section->addTable(['cellMargin' => 30]);
            $this->infoRow($letterTable, 'Nomor', '${letter_number}');
            $this->infoRow($letterTable, 'Perihal', '${letter_subject}');

            $section->addTextBreak();
            $section->addText('Yth.');
            $section->addText('${letter_recipient}');
            $section->addTextBreak();
            $section->addText('${letter_opening}', [], ['alignment' => 'both']);
            $section->addTextBreak();
            $section->addText('${letter_signer_position}', [], ['alignment' => 'right']);
            $section->addTextBreak(3);
            $section->addText('${letter_signer_name}', ['bold' => true], ['alignment' => 'right']);
            $section->addText('${letter_signer_rank}', [], ['alignment' => 'right']);

            $section->addPageBreak();

            // ---------- Notulen ----------
            $section->addText('NOTULEN RAPAT', ['bold' => true, 'size' => 14], ['alignment' => 'center']);
            $section->addText('${title}', ['bold' => true], ['alignment' => 'center']);
            $section->addTextBreak();

            $infoTable = $section->addTable(['cellMargin' => 30]);
            $this->infoRow($infoTable, 'Hari/Tanggal', '${meeting_date}');
            $this->infoRow($infoTable, 'Waktu', '${meeting_time}');
            $this->infoRow($infoTable, 'Tempat', '${location}');
            $this->infoRow($infoTable, 'Pimpinan Rapat', '${leader_name}');
            $this->infoRow($infoTable, 'Notulis', '${notetaker_name}');
            
            $section->addTextBreak();
            $section->addText('Agenda Pembahasan', ['bold' => true]);
            $section->addText('${agenda}');

            $section->addTextBreak();
            $section->addText('Ringkasan Rapat', ['bold' => true]);
            $section->addText('${summary}');

            $section->addTextBreak();
            $section->addText('Daftar Hadir', ['bold' => true]);

            $grid = $section->addTable([
                'borderSize'  => 6,
                'borderColor' => '000000',
                'cellMargin'  => 60,
            ]);

            $header = $grid->addRow();
            $header->addCell(700)->addText('No', ['bold' => true], ['alignment' => 'center']);
            $header->addCell(4000)->addText('Nama', ['bold' => true]);
            $header->addCell(4000)->addText('Instansi / Jabatan', ['bold' => true]);

            // Baris ini digandakan oleh cloneRowAndSetValues
            $row = $grid->addRow();
            $row->addCell(700)->addText('${attendee_no}', [], ['alignment' => 'center']);
            $row->addCell(4000)->addText('${attendee_name}');
            $row->addCell(4000)->addText('${attendee_agency}');

            IOFactory::createWriter($phpWord, 'Word2007')->save($path);

            $this->info("Template dibuat: {$path}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Gagal membuat template: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function infoRow(Table $table, string $label, string $value): void
    {
        $row = $table->addRow();
        $row->addCell(2000)->addText($label);
        $row->addCell(300)->addText(':');
        $row->addCell(6400)->addText($value);
    }
}