<?php

namespace Tests\Feature;

use App\Jobs\CleanupAudioJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class CleanupAudioJobTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_menghapus_berkas_dan_mengosongkan_audio_path(): void
    {
        $memo = $this->makeMemo($this->makeUser());
        Storage::disk('local')->put('audio/a.mp3', 'x');
        $job = $this->makeAudioJob($memo, ['audio_path' => 'audio/a.mp3']);

        (new CleanupAudioJob($job->id))->handle();

        Storage::disk('local')->assertMissing('audio/a.mp3');
        $this->assertNull($job->fresh()->audio_path);
    }

    public function test_aman_dijalankan_berulang_dan_untuk_berkas_yang_sudah_hilang(): void
    {
        $memo = $this->makeMemo($this->makeUser());
        $job  = $this->makeAudioJob($memo, ['audio_path' => 'audio/sudah-hilang.mp3']);

        (new CleanupAudioJob($job->id))->handle();
        (new CleanupAudioJob($job->id))->handle();

        $this->assertNull($job->fresh()->audio_path);
    }

    public function test_job_yang_tidak_ada_tidak_menimbulkan_error(): void
    {
        (new CleanupAudioJob(999999))->handle();

        $this->assertTrue(true);
    }
}