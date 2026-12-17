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
        Schema::create('notification_views', function (Blueprint $table): void {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 48);
            $table->ulid('source_id');
            $table->timestamp('read_at');
            $table->primary(['user_id', 'type', 'source_id']);
        });
    }

    public function down(): void
    {
        NotificationRollbackGuard::ensureDrained();
        Schema::dropIfExists('notification_views');
    }
};
