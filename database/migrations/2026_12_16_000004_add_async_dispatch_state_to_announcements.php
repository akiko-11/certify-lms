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
        Schema::table('announcements', function (Blueprint $table): void {
            $table->timestamp('dispatched_at')->nullable()->change();
            $table->ulid('fanout_cursor')->nullable();
            $table->timestamp('fanout_completed_at')->nullable();
            $table->timestamp('dispatch_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        NotificationRollbackGuard::ensureDrained();
        Schema::table('announcements', function (Blueprint $table): void {
            $table->timestamp('dispatched_at')->nullable(false)->change();
            $table->dropColumn(['fanout_cursor', 'fanout_completed_at', 'dispatch_failed_at']);
        });
    }
};
