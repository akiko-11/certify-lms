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
        Schema::table('notification_mail_claims', function (Blueprint $table): void {
            $table->string('status', 16)->nullable();
            $table->string('owner', 73)->nullable();
            $table->uuid('attempt_token')->nullable();
            $table->timestamp('state_changed_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        NotificationRollbackGuard::ensureDrained();
        Schema::table('notification_mail_claims', fn (Blueprint $table) => $table->dropColumn([
            'status', 'owner', 'attempt_token', 'state_changed_at', 'lease_expires_at',
        ]));
    }
};
