<?php

declare(strict_types=1);

use App\Services\NotificationRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_dispatches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('event_key', 160)->unique();
            $table->string('type', 48);
            $table->ulid('source_id');
            $table->ulid('recipient_id')->nullable();
            $table->json('context');
            $table->timestamp('enqueued_at')->nullable();
            $table->ulid('fanout_cursor')->nullable();
            $table->timestamps();

            $table->index(['enqueued_at', 'id']);
        });
    }

    public function down(): void
    {
        NotificationRollbackGuard::ensureDrained();
        Schema::dropIfExists('notification_dispatches');
    }
};
