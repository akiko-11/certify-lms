<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Payment;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckoutAttemptMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_attempt_column_can_be_reverted_and_reapplied_with_legacy_data(): void
    {
        $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        $migration = require database_path('migrations/2026_12_22_000003_add_checkout_only_attempt_started_at_to_payments_table.php');
        $this->assertTrue(Schema::hasColumn('payments', 'checkout_only_attempt_started_at'));

        $migration->down();
        try {
            $this->assertFalse(Schema::hasColumn('payments', 'checkout_only_attempt_started_at'));
            $payment = Payment::factory()->create();
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('payments', 'checkout_only_attempt_started_at'));
        $this->assertModelExists($payment);
        $this->assertNull($payment->fresh()->checkout_only_attempt_started_at);
    }
}
