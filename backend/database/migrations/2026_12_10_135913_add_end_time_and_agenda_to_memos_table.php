<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jam selesai rapat dan agenda pembahasan.
     */
    public function up(): void
    {
        Schema::table('memos', function (Blueprint $table): void {
            $table->time('meeting_end_time')->nullable()->after('meeting_time');
            $table->text('agenda')->nullable()->after('notetaker_name');
        });
    }

    public function down(): void
    {
        Schema::table('memos', function (Blueprint $table): void {
            $table->dropColumn(['meeting_end_time', 'agenda']);
        });
    }
};