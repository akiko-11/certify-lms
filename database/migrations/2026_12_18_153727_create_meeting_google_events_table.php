<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('meeting_google_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('meeting_id')->constrained('meetings')->cascadeOnDelete();
            $table->string('google_account_id');
            $table->string('google_event_id');
            $table->timestamps();

            $table->unique(['meeting_id', 'google_account_id'], 'meeting_google_events_meeting_account_unique');
            $table->unique(['google_account_id', 'google_event_id'], 'meeting_google_events_account_event_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meeting_google_events');
    }
};
