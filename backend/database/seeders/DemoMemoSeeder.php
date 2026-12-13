<?php

namespace Database\Seeders;

use App\Enums\AttendeeSource;
use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Models\AudioJob;
use App\Models\Memo;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoMemoSeeder extends Seeder
{
    /**
     * Memo contoh untuk pengembangan frontend dan demo.
     * Aman dijalankan berulang (berdasarkan pemilik + judul).
     */
    public function run(): void
    {
        $operator = User::where('email', 'operator@brida.test')->first();
        $admin    = User::where('email', 'admin@brida.test')->first();

        if ($operator === null || $admin === null) {
            $this->command?->warn('Akun belum ada. Jalankan UserSeeder terlebih dahulu.');

            return;
        }

        $this->seedCompletedOperatorMemo($operator);
        $this->seedDraftMemo($operator);
        $this->seedFailedMemo($operator);
        $this->seedAdminMemo($admin);

        $this->command?->info('Memo contoh diproses.');
    }

    private function seedCompletedOperatorMemo(User $owner): void
    {
        $minutes = "## Ringkasan Rapat\n\nRapat membahas kesiapan pelaporan inovasi daerah tahun 2026.\n\n"
            ."### Poin Pembahasan\n- Dua puluh indikator inovasi harus dipenuhi sebelum dokumen dinyatakan valid\n"
            ."- Verifikasi dokumen masih dilakukan manual dan memakan waktu\n- Sistem lokal Sigap Inovasi menjadi rujukan pelaporan tingkat kota\n\n"
            ."### Keputusan\n- Proses notulensi akan diotomatisasi\n- Hasil notulen diekspor dalam satu berkas PDF\n\n"
            ."### Tindak Lanjut\n- Tim pengembang menyiapkan prototipe\n- Dinas terkait menyerahkan contoh data dokumen";

        $html = '<h2>Ringkasan Rapat</h2>'
            .'<p>Rapat membahas kesiapan pelaporan inovasi daerah tahun 2026.</p>'
            .'<h3>Poin Pembahasan</h3><ul>'
            .'<li>Dua puluh indikator inovasi harus dipenuhi sebelum dokumen dinyatakan valid</li>'
            .'<li>Verifikasi dokumen masih dilakukan manual dan memakan waktu</li>'
            .'<li>Sistem lokal Sigap Inovasi menjadi rujukan pelaporan tingkat kota</li></ul>'
            .'<h3>Keputusan</h3><ul>'
            .'<li>Proses notulensi akan diotomatisasi</li>'
            .'<li>Hasil notulen diekspor dalam satu berkas PDF</li></ul>'
            .'<h3>Tindak Lanjut</h3><ul>'
            .'<li>Tim pengembang menyiapkan prototipe</li>'
            .'<li>Dinas terkait menyerahkan contoh data dokumen</li></ul>';

        $memo = $this->createMemo(
            $owner,
            'Rapat Koordinasi Pelaporan Inovasi Daerah',
            [
                'meeting_date'      => now()->subDays(7)->toDateString(),
                'meeting_time'      => '09:30',
                'meeting_end_time'  => '11:00',
                'agenda'            => "1. Pembukaan\n2. Pemaparan kesiapan pelaporan inovasi\n3. Diskusi dan tanggapan\n4. Penutup",
                'location'          => 'Ruang Rapat Brida',
                'leader_name'       => 'Dr. Andi Pratama',
                'notetaker_name'    => 'Siti Rahma',
                'summary_text'      => $html,
                'ai_raw_json'       => [
                    'job_id'             => 'demo-job-completed',
                    'status'             => 'completed',
                    'transcript'         => 'Baik, kita mulai rapat koordinasi pelaporan inovasi daerah hari ini ...',
                    'structured_minutes' => $minutes,
                ],
                'status' => MemoStatus::Completed,
            ],
            [
                'letter_number'     => '005/123/Brida/XI/2026',
                'subject'           => 'Undangan Rapat Koordinasi Pelaporan Inovasi',
                'letter_date'       => now()->subDays(12)->toDateString(),
                'recipient'         => 'Kepala Dinas Terkait di Lingkungan Pemerintah Kota Makassar',
                'opening_paragraph' => "Dengan hormat,\nBersama ini kami mengundang Bapak/Ibu untuk menghadiri rapat koordinasi pelaporan inovasi daerah yang akan dilaksanakan pada waktu dan tempat sebagaimana tercantum.",
                'signer_name'       => 'Dr. Andi Pratama',
                'signer_position'   => 'Kepala Badan Riset dan Inovasi Daerah',
                'signer_rank'       => 'Pembina Utama Muda',
            ],
            [
                ['name' => 'Budi Santoso', 'agency_or_position' => 'Dinas Kominfo', 'source' => AttendeeSource::SigapSync],
                ['name' => 'Rina Wulandari', 'agency_or_position' => 'Bappeda', 'source' => AttendeeSource::SigapSync],
                ['name' => 'Ahmad Fauzi', 'agency_or_position' => 'Dinas Pendidikan', 'source' => AttendeeSource::Manual],
            ]
        );

        $this->createAudioJob($memo, 'demo-job-completed', AudioJobStatus::Completed);
    }

    private function seedDraftMemo(User $owner): void
    {
        $this->createMemo(
            $owner,
            'Rapat Evaluasi Triwulan (Draf)',
            [
                'meeting_date' => now()->addDays(3)->toDateString(),
                'meeting_time' => '13:00',
                'location'     => 'Aula Kantor Walikota',
                'leader_name'  => 'Ir. Hasanuddin',
                'status'       => MemoStatus::Draft,
            ],
            null,
            [['name' => 'Dewi Lestari', 'agency_or_position' => 'Inspektorat', 'source' => AttendeeSource::Manual]]
        );
    }

    private function seedFailedMemo(User $owner): void
    {
        $memo = $this->createMemo(
            $owner,
            'Rapat Pembahasan Anggaran (Gagal Diproses)',
            [
                'meeting_date'   => now()->subDays(2)->toDateString(),
                'meeting_time'   => '10:00',
                'location'       => 'Ruang Rapat Bappeda',
                'leader_name'    => 'Hj. Nurhayati',
                'notetaker_name' => 'Siti Rahma',
                'status'         => MemoStatus::Failed,
                'error_message'  => 'Pemrosesan AI gagal. Silakan unggah ulang audio.',
            ],
            null,
            []
        );

        $this->createAudioJob($memo, 'demo-job-failed', AudioJobStatus::Failed);
    }

    private function seedAdminMemo(User $admin): void
    {
        $this->createMemo(
            $admin,
            'Rapat Internal Admin',
            [
                'meeting_date'   => now()->subDays(1)->toDateString(),
                'meeting_time'   => '15:00',
                'location'       => 'Ruang Admin',
                'leader_name'    => 'Admin Brida',
                'notetaker_name' => 'Admin Brida',
                'summary_text'   => '<h2>Ringkasan</h2><ul><li>Memo ini milik admin dan tidak terlihat oleh operator.</li></ul>',
                'status'         => MemoStatus::Completed,
            ],
            null,
            [['name' => 'Admin Brida', 'agency_or_position' => 'Brida', 'source' => AttendeeSource::Manual]]
        );
    }

    /**
     * Buat memo bila belum ada (pemilik + judul), beserta surat dan peserta.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $letter
     * @param  array<int, array<string, mixed>>  $attendees
     */
    private function createMemo(User $owner, string $title, array $attributes, ?array $letter, array $attendees): Memo
    {
        return DB::transaction(function () use ($owner, $title, $attributes, $letter, $attendees): Memo {
            $memo = Memo::firstOrCreate(['user_id' => $owner->id, 'title' => $title], $attributes);

            if ($memo->wasRecentlyCreated) {
                if ($letter !== null) {
                    $memo->letter()->create($letter);
                }

                if ($attendees !== []) {
                    $memo->attendees()->createMany($attendees);
                }
            }

            return $memo;
        });
    }

    private function createAudioJob(Memo $memo, string $jobId, AudioJobStatus $status): void
    {
        AudioJob::firstOrCreate(
            ['job_id' => $jobId],
            ['memo_id' => $memo->id, 'audio_path' => null, 'file_size' => 5_242_880, 'duration' => 300, 'status' => $status]
        );
    }
}