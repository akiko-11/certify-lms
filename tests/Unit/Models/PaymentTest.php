<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\PaymentStatus;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_persists_all_statuses_without_creating_quota_transactions(): void
    {
        foreach (PaymentStatus::cases() as $status) {
            $payment = Payment::factory()->{$status->value}()->create()->fresh();

            $this->assertTrue(Str::isUlid($payment->id));
            $this->assertSame($status, $payment->status);
            $this->assertIsInt($payment->quantity);
            $this->assertIsInt($payment->amount);
            $this->assertSame(
                in_array($status, [PaymentStatus::Completed, PaymentStatus::Refunded], true),
                $payment->paid_at !== null,
            );
        }

        $this->assertSame(PaymentStatus::Pending, Payment::factory()->create()->fresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public function test_paid_at_round_trips_in_utc(): void
    {
        $localTime = Carbon::parse('2026-12-22 09:30:00', 'Asia/Tokyo');
        $payment = Payment::factory()->completed()->create(['paid_at' => $localTime])->fresh();

        $this->assertSame('2026-12-22 00:30:00', $payment->getRawOriginal('paid_at'));
        $this->assertSame('2026-12-22T00:30:00+00:00', $payment->paid_at->toIso8601String());
        $this->assertSame('Asia/Tokyo', $localTime->timezoneName);
    }

    public function test_relationships_preserve_purchase_history_after_a_pack_change_and_withdrawal(): void
    {
        $payment = Payment::factory()->completed()->create();
        $buyer = $payment->user;
        $pack = $payment->meetingPack;
        $transaction = MeetingQuotaTransaction::factory()
            ->for($buyer)
            ->purchased($payment->quantity, $payment->id)
            ->create();

        $this->assertTrue($buyer->payments()->firstOrFail()->is($payment));
        $this->assertTrue($pack->payments()->firstOrFail()->is($payment));
        $this->assertTrue($payment->quotaTransaction->is($transaction));
        $this->assertTrue($transaction->relatedPayment->is($payment));

        $pack->update([
            'name' => '更新後のパック',
            'meeting_count' => $payment->quantity + 1,
            'price' => $payment->amount + 100,
        ]);
        $buyer->delete();

        $stored = $payment->fresh();
        $this->assertTrue($stored->user->is($buyer));
        $this->assertTrue($stored->user->trashed());
        $this->assertTrue($stored->meetingPack->is($pack));
        $this->assertSame($payment->pack_name, $stored->pack_name);
        $this->assertSame($payment->quantity, $stored->quantity);
        $this->assertSame($payment->amount, $stored->amount);
    }
}
