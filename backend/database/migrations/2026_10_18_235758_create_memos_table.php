<?php

use App\Enums\MemoStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->date('meeting_date')->index();
            $table->time('meeting_time')->nullable();
            $table->string('location')->nullable();
            $table->string('leader_name')->nullable();
            $table->string('notetaker_name')->nullable();
            $table->longText('summary_text')->nullable();
            $table->json('ai_raw_json')->nullable();
            $table->string('status', 20)->default(MemoStatus::Draft->value)->index();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memos');
    }
};