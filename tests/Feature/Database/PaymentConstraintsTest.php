<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_multiple_operations_and_null_stripe_ids_are_allowed(): void
    {
        $first = Payment::factory()->create();
        $second = Payment::factory()->for($first->user)->for($first->meetingPack)->create();
        $third = Payment::factory()->for(User::factory()->student())->for($first->meetingPack)
            ->create(['operation_id' => $first->operation_id]);

        $this->assertNotSame($first->operation_id, $second->operation_id);
        $this->assertSame($first->operation_id, $third->operation_id);
        $this->assertDatabaseCount('payments', 3);
        $this->assertSame(3, Payment::whereNull('stripe_checkout_session_id')->whereNull('stripe_payment_intent_id')->count());
    }

    /** @dataProvider uniqueColumnProvider */
    public function test_purchase_uniqueness(string $column): void
    {
        $first = Payment::factory()->completed()->create();
        $duplicate = Payment::factory()->for($first->user)->for($first->meetingPack);

        $this->expectException(UniqueConstraintViolationException::class);

        $duplicate->create([$column => $first->{$column}]);
    }

    public static function uniqueColumnProvider(): array
    {
        return [
            ['operation_id'],
            ['stripe_checkout_session_id'],
            ['stripe_payment_intent_id'],
        ];
    }

    public function test_stripe_id_uniqueness_is_case_sensitive(): void
    {
        Payment::factory()->create([
            'stripe_checkout_session_id' => 'cs_test_Case',
            'stripe_payment_intent_id' => 'pi_test_Case',
        ]);
        Payment::factory()->create([
            'stripe_checkout_session_id' => 'cs_test_case',
            'stripe_payment_intent_id' => 'pi_test_case',
        ]);

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_quota_allows_multiple_null_payment_references_but_rejects_a_duplicate_purchase(): void
    {
        $payment = Payment::factory()->completed()->create();
        MeetingQuotaTransaction::factory()->count(2)->for($payment->user)->create();
        $this->assertSame(2, MeetingQuotaTransaction::whereNull('related_payment_id')->count());

        $purchase = MeetingQuotaTransaction::factory()->for($payment->user)->purchased($payment->quantity, $payment->id);
        $purchase->create();

        $this->expectException(UniqueConstraintViolationException::class);

        $purchase->create();
    }

    public function test_quota_rejects_a_missing_payment(): void
    {
        $this->assertForeignKeyViolation(
            1452,
            fn () => MeetingQuotaTransaction::factory()->purchased(1, (string) Str::ulid())->create(),
        );
    }

    public function test_foreign_key_restricts_pack_and_buyer_deletion(): void
    {
        $payment = Payment::factory()->create();

        $this->assertForeignKeyViolation(1451, fn () => $payment->meetingPack->delete());
        $this->assertForeignKeyViolation(1451, fn () => $payment->user->forceDelete());
    }

    public function test_foreign_key_restricts_deletion_of_a_payment_referenced_by_the_ledger(): void
    {
        $payment = Payment::factory()->completed()->create();
        MeetingQuotaTransaction::factory()->for($payment->user)->purchased($payment->quantity, $payment->id)->create();

        $this->assertForeignKeyViolation(1451, fn () => $payment->delete());
    }

    private function assertForeignKeyViolation(int $errorCode, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected MySQL to reject the operation with a foreign-key error.');
        } catch (QueryException $exception) {
            $this->assertSame($errorCode, (int) $exception->errorInfo[1]);
        }
    }
}
