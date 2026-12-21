<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_chat_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('enrollment_id')->nullable()->constrained('enrollments')->nullOnDelete();
            $table->foreignUlid('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->string('context_type', 20)->default('general');
            $table->string('title', 100);
            $table->boolean('title_manually_edited')->default(false);
            $table->timestamp('last_message_at')->nullable();
            $table->ulid('pending_response_id')->nullable();
            $table->timestamp('processing_expires_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'section_id']);
            $table->index(['user_id', 'last_message_at', 'id']);
            $table->index(['processing_expires_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_conversations');
    }
};
