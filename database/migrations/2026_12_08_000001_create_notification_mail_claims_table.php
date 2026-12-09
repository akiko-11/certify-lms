<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_mail_claims', function (Blueprint $table): void {
            $table->string('notifiable_type');
            $table->ulid('notifiable_id');
            $table->string('type', 48);
            $table->ulid('source_id');
            $table->timestamp('created_at');

            $table->primary(['notifiable_type', 'notifiable_id', 'type', 'source_id'], 'notification_mail_claims_event_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_mail_claims');
    }
};
