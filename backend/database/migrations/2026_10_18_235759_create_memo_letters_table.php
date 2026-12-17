<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memo_letters', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('memo_id')->unique()->constrained('memos')->cascadeOnDelete();
            $table->string('letter_number')->nullable();
            $table->string('subject')->nullable();
            $table->date('letter_date')->nullable();
            $table->string('recipient')->nullable();
            $table->text('opening_paragraph')->nullable();
            $table->string('signer_name')->nullable();
            $table->string('signer_position')->nullable();
            $table->string('signer_rank')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memo_letters');
    }
};