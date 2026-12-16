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
        Schema::table('notifications', fn (Blueprint $table) => $table->index(
            ['type', 'source_id', 'notifiable_type', 'notifiable_id'],
            'notifications_announcement_fanout',
        ));
    }

    public function down(): void
    {
        NotificationRollbackGuard::ensureDrained();
        Schema::table('notifications', fn (Blueprint $table) => $table->dropIndex('notifications_announcement_fanout'));
    }
};
