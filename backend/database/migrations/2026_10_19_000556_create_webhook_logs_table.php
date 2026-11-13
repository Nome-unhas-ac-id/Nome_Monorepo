<?php

use App\Enums\WebhookLogStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_logs', function (Blueprint $table): void {
            $table->id();
            $table->json('payload')->nullable();
            $table->string('signature')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('status', 20)->default(WebhookLogStatus::Received->value)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_logs');
    }
};