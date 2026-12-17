<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API key AI milik pengguna (Gemini, OpenAI, Claude, Groq, OpenRouter), satu per
 * provider. Key disimpan terenkripsi (APP_KEY) dan hanya dikirim ke layanan AI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_ai_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 30);
            $table->text('api_key');
            $table->string('hint', 8);
            $table->timestamps();

            $table->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_ai_keys');
    }
};
