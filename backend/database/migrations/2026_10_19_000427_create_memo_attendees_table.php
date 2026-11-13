<?php

use App\Enums\AttendeeSource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memo_attendees', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('memo_id')->constrained('memos')->cascadeOnDelete();
            $table->string('name');
            $table->string('agency_or_position')->nullable();
            $table->string('source', 20)->default(AttendeeSource::Manual->value);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memo_attendees');
    }
};