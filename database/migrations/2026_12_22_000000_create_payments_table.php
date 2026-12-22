<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('meeting_pack_id')->constrained()->restrictOnDelete();
            $table->string('pack_name', 100);
            $table->unsignedSmallInteger('quantity');
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->ulid('operation_id');
            $table->string('stripe_checkout_session_id')->collation('utf8mb4_bin')->nullable()->unique('payments_stripe_session_unique');
            $table->string('stripe_payment_intent_id')->collation('utf8mb4_bin')->nullable()->unique('payments_stripe_intent_unique');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'operation_id']);
            $table->index(['meeting_pack_id', 'status']);
            $table->index(['meeting_pack_id', 'created_at', 'id'], 'payments_pack_history_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
