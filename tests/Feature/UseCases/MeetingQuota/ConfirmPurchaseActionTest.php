<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Enums\StripeWebhookResult;
use App\Exceptions\MeetingQuota\StripeCheckoutException;
use App\Models\Enrollment;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Services\MeetingQuotaService;
use App\Services\StripeCheckoutClient;
use App\UseCases\MeetingQuota\ConfirmPurchaseAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Stripe\Checkout\Session;
use Stripe\Event;
use Tests\TestCase;

#[Group('external-api')]
#[Group('stripe')]
class ConfirmPurchaseActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_event_commits_the_purchase_and_ledger_only_once(): void
    {
        $payment = $this->payment();
        $this->mock(StripeCheckoutClient::class)->shouldNotReceive('retrieve');
        $confirm = app(ConfirmPurchaseAction::class);

        $this->assertSame(StripeWebhookResult::Completed, $confirm($this->event($payment)));
        $this->assertSame(StripeWebhookResult::Duplicate, $confirm($this->event($payment)));
        $this->assertSame(StripeWebhookResult::Duplicate, $confirm($this->event($payment, eventId: 'evt_other', created: 1800000001)));
        $payment->refresh();
        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertSame('cs_test_confirm', $payment->stripe_checkout_session_id);
        $this->assertSame('pi_test_confirm', $payment->stripe_payment_intent_id);
        $this->assertSame(1800000000, $payment->paid_at->timestamp);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'related_payment_id' => $payment->id,
            'user_id' => $payment->user_id,
            'type' => 'purchased',
            'amount' => $payment->quantity,
        ]);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        $this->assertSame(0, $payment->user->max_meetings);
        $this->assertSame($payment->quantity, app(MeetingQuotaService::class)->remaining($payment->user));
    }

    /** @dataProvider mismatchProvider */
    public function test_inconsistent_events_never_add_quota(array $overrides, array $paymentValues, StripeWebhookResult $expected): void
    {
        $payment = $this->payment($paymentValues);
        $overrides = array_map(fn ($value) => $value === 'unknown-ulid' ? (string) Str::ulid() : $value, $overrides);
        if (isset($overrides['metadata_user'])) {
            $overrides['metadata'] = ['payment_id' => $payment->id, 'user_id' => (string) Str::ulid()];
            unset($overrides['metadata_user']);
        }
        if (isset($overrides['metadata_payment'])) {
            $overrides['metadata'] = ['payment_id' => (string) Str::ulid(), 'user_id' => $payment->user_id];
            unset($overrides['metadata_payment']);
        }

        $this->assertSame($expected, app(ConfirmPurchaseAction::class)($this->event($payment, $overrides)));
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->paid_at);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public static function mismatchProvider(): array
    {
        $mismatch = StripeWebhookResult::Mismatch;

        return [
            [['metadata_payment' => true], [], StripeWebhookResult::PurchaseNotFound],
            [['metadata_user' => true], [], $mismatch],
            [['client_reference_id' => 'unknown-ulid'], [], $mismatch],
            [[], ['stripe_checkout_session_id' => 'cs_test_other'], $mismatch],
            [[], ['stripe_payment_intent_id' => 'pi_test_other'], $mismatch],
            [['amount_total' => 1], [], $mismatch],
            [['amount_total' => '1'], ['amount' => 1], $mismatch],
            [['currency' => 'usd'], [], $mismatch],
            [['mode' => 'subscription'], [], $mismatch],
            [['payment_method_types' => ['card', 'konbini']], [], $mismatch],
            [['livemode' => true], [], $mismatch],
            [['payment_status' => 'unpaid'], [], StripeWebhookResult::Ignored],
            [['payment_intent' => null], [], $mismatch],
            [['status' => 'open'], [], $mismatch],
        ];
    }

    public function test_success_without_a_saved_checkout_request_cannot_adopt_a_session(): void
    {
        $payment = Payment::factory()->create();
        $this->assertSame(StripeWebhookResult::Mismatch, app(ConfirmPurchaseAction::class)($this->event($payment)));
        $this->assertNull($payment->fresh()->stripe_checkout_session_id);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    /** @dataProvider identifiersProvider */
    public function test_identifiers_used_by_another_purchase_roll_back_the_entire_update(array $identifiers): void
    {
        Payment::factory()->create($identifiers);
        $payment = $this->payment();
        $this->assertSame(StripeWebhookResult::Mismatch, app(ConfirmPurchaseAction::class)($this->event($payment)));
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->stripe_checkout_session_id);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public static function identifiersProvider(): array
    {
        return [
            [['stripe_checkout_session_id' => 'cs_test_confirm']],
            [['stripe_payment_intent_id' => 'pi_test_confirm']],
        ];
    }

    public function test_expiry_failed_recovery_and_late_events_preserve_one_grant(): void
    {
        $payment = $this->payment();
        $client = $this->mock(StripeCheckoutClient::class);
        $confirm = app(ConfirmPurchaseAction::class);
        $expired = $this->event($payment, ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null], 'checkout.session.expired');
        $this->assertSame(StripeWebhookResult::Ignored, $confirm($this->event($payment, type: 'payment_intent.payment_failed')));
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(StripeWebhookResult::Expired, $confirm($expired));
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        $this->assertSame(StripeWebhookResult::Duplicate, $confirm($expired));
        $this->assertDatabaseCount('meeting_quota_transactions', 0);

        $level = DB::transactionLevel();
        $paid = $this->event($payment);
        $client->shouldReceive('retrieve')->with('cs_test_confirm')->times(3)
            ->andReturnUsing(
                fn (): Session => $expired->data->object,
                fn () => throw new StripeCheckoutException('result_unknown'),
                function () use ($level, $paid): Session {
                    $this->assertSame($level, DB::transactionLevel());

                    return $paid->data->object;
                },
            );
        $this->assertSame(StripeWebhookResult::Mismatch, $confirm($paid));
        $this->assertSame(StripeWebhookResult::RetryableFailure, $confirm($paid));
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        $this->assertSame(StripeWebhookResult::Completed, $confirm($paid));
        $this->assertSame(StripeWebhookResult::Duplicate, $confirm($expired));
        $this->assertSame(StripeWebhookResult::Ignored, $confirm($this->event($payment, type: 'payment_intent.payment_failed')));
        $this->assertSame(PaymentStatus::Completed, $payment->fresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
    }

    public function test_refunded_and_inconsistent_completed_purchases_are_never_granted_again(): void
    {
        $payment = $this->payment(['status' => PaymentStatus::Refunded]);
        $confirm = app(ConfirmPurchaseAction::class);
        $this->assertSame(StripeWebhookResult::Ignored, $confirm($this->event($payment)));
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);

        $completed = $this->payment(['status' => PaymentStatus::Completed]);
        $this->assertSame(StripeWebhookResult::Mismatch, $confirm($this->event($completed)));
        $pending = $this->payment();
        $pending->quotaTransaction()->create([
            'type' => 'purchased',
            'user_id' => $pending->user_id,
            'amount' => $pending->quantity,
            'occurred_at' => now(),
        ]);
        $this->assertSame(StripeWebhookResult::Mismatch, $confirm($this->event($pending)));
        $this->assertSame(PaymentStatus::Pending, $pending->fresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
    }

    public function test_settles_the_original_purchase_after_withdrawal_and_pack_changes(): void
    {
        $payment = $this->payment();
        $buyer = $payment->user;
        Enrollment::factory()->for($buyer)->passed()->create();
        $buyer->update(['status' => 'graduated', 'plan_expires_at' => now()->subDay(), 'max_meetings' => 5]);
        $buyer->delete();
        $payment->meetingPack->update([
            'price' => $payment->amount + 100,
            'meeting_count' => $payment->quantity + 1,
            'name' => '変更後',
            'status' => 'archived',
        ]);

        $this->assertSame(StripeWebhookResult::Completed, app(ConfirmPurchaseAction::class)($this->event($payment)));
        $stored = $payment->fresh();
        $this->assertSame($payment->pack_name, $stored->pack_name);
        $this->assertSame($payment->amount, $stored->amount);
        $this->assertSame($payment->quantity, $stored->quotaTransaction->amount);
        $this->assertTrue($stored->user->trashed());
        $this->assertSame($buyer->status, $stored->user->status);
        $this->assertSame($buyer->plan_expires_at->timestamp, $stored->user->plan_expires_at->timestamp);
        $this->assertSame(5, $stored->user->max_meetings);
        $this->assertFalse($stored->user->enrollments()->learning()->exists());
    }

    /** @dataProvider writeStageProvider */
    public function test_temporary_write_failure_rolls_back_and_resend_recovers(string $stage): void
    {
        $payment = $this->payment();
        $fail = true;
        $failOnce = function () use (&$fail): void {
            if ($fail) {
                $fail = false;

                throw new \RuntimeException('Simulated temporary write failure.');
            }
        };
        if ($stage === 'ledger') {
            MeetingQuotaTransaction::creating($failOnce);
        } else {
            Payment::updated($failOnce);
        }

        $confirm = app(ConfirmPurchaseAction::class);
        $event = $this->event($payment);
        $this->assertSame(StripeWebhookResult::RetryableFailure, $confirm($event));
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertNull($payment->stripe_checkout_session_id);
        $this->assertNull($payment->stripe_payment_intent_id);
        $this->assertNull($payment->paid_at);
        $this->assertSame(StripeWebhookResult::Completed, $confirm($event));
        $this->assertSame(StripeWebhookResult::Duplicate, $confirm($event));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
    }

    public static function writeStageProvider(): array
    {
        return [['ledger'], ['payment']];
    }

    private function payment(array $attributes = []): Payment
    {
        config(['stripe.mode' => 'test', 'stripe.secret_key' => null]);
        $payment = Payment::factory()->create($attributes);
        $payment->checkout_parameters = [
            'client_reference_id' => $payment->id,
            'metadata' => ['payment_id' => $payment->id, 'user_id' => $payment->user_id],
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'jpy', 'unit_amount' => $payment->amount]]],
        ];
        $payment->save();

        return $payment;
    }

    private function event(
        Payment $payment,
        array $attributes = [],
        string $type = 'checkout.session.completed',
        string $eventId = 'evt_confirm',
        int $created = 1800000000,
    ): Event {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'created' => $created,
            'livemode' => false,
            'data' => ['object' => $attributes + [
                'object' => 'checkout.session',
                'id' => 'cs_test_confirm',
                'metadata' => ['payment_id' => $payment->id, 'user_id' => $payment->user_id],
                'client_reference_id' => $payment->id,
                'amount_total' => $payment->amount,
                'currency' => 'jpy',
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'payment_status' => 'paid',
                'status' => 'complete',
                'payment_intent' => 'pi_test_confirm',
                'livemode' => false,
            ]],
        ]);
    }
}
