<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provider dan model STT/LLM per unggahan. Saat unggah: pilihan pengguna atau
 * default yang ditetapkan layanan AI. Setelah selesai: yang benar-benar dipakai
 * (bisa provider cadangan). Null pada job lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audio_jobs', function (Blueprint $table): void {
            $table->string('stt_provider', 50)->nullable()->after('status');
            $table->string('stt_model', 200)->nullable()->after('stt_provider');
            $table->string('llm_provider', 50)->nullable()->after('stt_model');
            $table->string('llm_model', 200)->nullable()->after('llm_provider');
        });
    }

    public function down(): void
    {
        Schema::table('audio_jobs', function (Blueprint $table): void {
            $table->dropColumn(['stt_provider', 'stt_model', 'llm_provider', 'llm_model']);
        });
    }
};
