<?php

use App\Enums\AudioJobStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audio_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('memo_id')->constrained('memos')->cascadeOnDelete();
            $table->string('job_id')->nullable()->unique();
            $table->string('audio_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->string('status', 20)->default(AudioJobStatus::Pending->value)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audio_jobs');
    }
};