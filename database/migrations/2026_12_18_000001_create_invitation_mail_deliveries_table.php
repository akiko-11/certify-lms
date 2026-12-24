<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitation_mail_deliveries', function (Blueprint $table): void {
            $table->foreignUlid('invitation_id')->primary()->constrained('invitations')->restrictOnDelete();
            $table->string('status', 24)->default('pending');
            $table->string('failure_reason', 32)->nullable();
            $table->timestamp('enqueued_at')->nullable();
            $table->uuid('attempt_token')->nullable();
            $table->uuid('job_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_mail_deliveries');
    }
};
