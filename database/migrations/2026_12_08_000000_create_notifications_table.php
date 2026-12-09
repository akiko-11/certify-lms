<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('notifiable_type');
            $table->ulid('notifiable_id');
            $table->string('type', 48);
            $table->ulid('source_id');
            $table->ulid('chat_room_id')->nullable();
            $table->ulid('qa_thread_id')->nullable();
            $table->foreignUlid('qa_reply_id')->nullable()->constrained('qa_replies')->cascadeOnDelete();
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['notifiable_type', 'notifiable_id', 'type', 'source_id'], 'notifications_recipient_event_unique');
            $table->index(['notifiable_type', 'notifiable_id', 'created_at', 'id'], 'notifications_recipient_order');
            $table->index(['notifiable_type', 'notifiable_id', 'read_at', 'created_at', 'id'], 'notifications_recipient_unread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
