<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Exceptions\MeetingQuota\PurchaseStartException;
use App\Exceptions\MeetingQuota\StripeCheckoutException;
use App\Models\Enrollment;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingPackSale;
use App\Services\StripeCheckoutClient;
use App\UseCases\MeetingQuota\StartPurchaseAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Stripe\Checkout\Session;
use Tests\TestCase;

class StartPurchaseActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['stripe.mode' => 'test', 'stripe.secret_key' => 'sk_test_fixture']);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_starts_checkout_for_one_pack_after_committing_the_purchase(): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->withCount(3)->withPrice(3000)->create();
        $operation = (string) Str::ulid();
        $level = DB::transactionLevel();

        $this->mock(StripeCheckoutClient::class)
            ->shouldReceive('create')->once()
            ->andReturnUsing(function (array $parameters, string $key) use ($buyer, $level, $pack): Session {
                $payment = Payment::sole();
                $this->assertSame($level, DB::transactionLevel());
                $this->assertSame('meeting-quota-checkout:'.$payment->id, $key);
                $this->assertSame('payment', $parameters['mode']);
                $this->assertSame('hosted_page', $parameters['ui_mode']);
                $this->assertSame(['card'], $parameters['payment_method_types']);
                $this->assertSame(1, $parameters['line_items'][0]['quantity']);
                $this->assertEquals(['currency' => 'jpy', 'unit_amount' => 3000, 'product_data' => ['name' => $pack->name]], $parameters['line_items'][0]['price_data']);
                $this->assertEquals(['payment_id' => $payment->id, 'user_id' => $buyer->id], $parameters['metadata']);
                $this->assertSame($payment->id, $parameters['client_reference_id']);
                $this->assertSame(rtrim(config('app.url'), '/').'/meeting-quota/success?session_id={CHECKOUT_SESSION_ID}', $parameters['success_url']);
                $this->assertSame(rtrim(config('app.url'), '/').'/meeting-quota/checkout', $parameters['cancel_url']);

                return $this->openSession();
            });

        $result = app(StartPurchaseAction::class)($buyer, $pack->id, 3000, 3, $operation);
        $this->assertSame('checkout', $result->destination);
        $this->assertSame('https://checkout.stripe.com/c/pay/test', $result->checkoutUrl);
        $payment = $result->payment->fresh();
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame($pack->name, $payment->pack_name);
        $this->assertSame(3, $payment->quantity);
        $this->assertSame(3000, $payment->amount);
        $this->assertSame('cs_test_start', $payment->stripe_checkout_session_id);
        $this->assertNull($payment->paid_at);
        $this->assertSame(0, $buyer->fresh()->max_meetings);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    /** @dataProvider invalidBuyerProvider */
    public function test_rejects_ineligible_buyer(string $scenario): void
    {
        $buyer = match ($scenario) {
            'coach' => $this->buyer(['role' => 'coach']),
            'graduated' => $this->buyer(['status' => 'graduated']),
            'unstarted' => $this->buyer(['plan_started_at' => null]),
            'future_start' => $this->buyer(['plan_started_at' => now()->addSecond()]),
            'expired' => $this->buyer(['plan_expires_at' => now()->subSecond()]),
            default => $this->buyer(),
        };
        if ($scenario === 'deleted') {
            $buyer->delete();
        }
        if ($scenario === 'no_learning') {
            $buyer->enrollments()->update(['status' => 'passed']);
        }
        $pack = MeetingPack::factory()->published()->create();
        $this->mock(StripeCheckoutClient::class)->shouldNotReceive('create');

        $this->assertReason(
            in_array($scenario, ['coach', 'graduated', 'deleted'], true) ? 'not_allowed' : 'not_eligible',
            fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid()),
        );
        $this->assertDatabaseCount('payments', 0);
    }

    public static function invalidBuyerProvider(): array
    {
        return array_map(fn (string $scenario) => [$scenario], [
            'coach', 'graduated', 'deleted', 'no_learning', 'unstarted', 'future_start', 'expired',
        ]);
    }

    /** @dataProvider invalidPackProvider */
    public function test_rejects_unavailable_or_changed_pack(string $scenario, string $reason): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->withPrice(3000)->withCount(3)->create();
        match ($scenario) {
            'draft' => $pack->update(['status' => 'draft']),
            'deleted' => $pack->delete(),
            'free' => $pack->update(['price' => 0]),
            'too_cheap' => $pack->update(['price' => 49]),
            'too_expensive' => $pack->update(['price' => 1000001]),
            'invalid_quantity' => $pack->update(['meeting_count' => 101]),
            'price_changed' => $pack->update(['price' => 3100]),
            'quantity_changed' => $pack->update(['meeting_count' => 2]),
            default => null,
        };
        $this->mock(StripeCheckoutClient::class)->shouldNotReceive('create');

        $this->assertReason($reason, fn () => app(StartPurchaseAction::class)(
            $buyer,
            $pack->id,
            $scenario === 'tampered' ? 50 : 3000,
            3,
            $scenario === 'operation' ? 'invalid' : (string) Str::ulid(),
        ));
        $this->assertDatabaseCount('payments', 0);
    }

    public static function invalidPackProvider(): array
    {
        return [
            ['draft', 'pack_unavailable'],
            ['deleted', 'pack_unavailable'],
            ['free', 'pack_unavailable'],
            ['too_cheap', 'pack_unavailable'],
            ['too_expensive', 'pack_unavailable'],
            ['invalid_quantity', 'pack_unavailable'],
            ['price_changed', 'pack_changed'],
            ['quantity_changed', 'pack_changed'],
            ['tampered', 'pack_changed'],
            ['operation', 'invalid_input'],
        ];
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_sale_list_and_purchase_use_price_boundaries_and_allow_separate_operations(): void
    {
        $buyer = $this->buyer(['max_meetings' => 5, 'plan_started_at' => now()]);
        $minimum = MeetingPack::factory()->published()->withPrice(50)->create();
        $maximum = MeetingPack::factory()->published()->withPrice(1000000)->create();
        MeetingPack::factory()->published()->withPrice(49)->create();
        MeetingPack::factory()->draft()->withPrice(50)->create();
        $this->assertEqualsCanonicalizing([$minimum->id, $maximum->id], app(MeetingPackSale::class)->available()->pluck('id')->all());
        $this->mock(StripeCheckoutClient::class)->shouldReceive('create')->times(3)
            ->andReturn($this->openSession('cs_min_1'), $this->openSession('cs_min_2'), $this->openSession('cs_max'));

        foreach ([$minimum, $minimum, $maximum] as $pack) {
            $result = app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid());
            $this->assertSame($pack->price, $result->payment->amount);
        }
        $this->assertDatabaseCount('payments', 3);
        $this->assertSame(5, $buyer->fresh()->max_meetings);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_unknown_result_reuses_exact_parameters_despite_changes_then_retrieves_saved_session(): void
    {
        $this->freezeSecond();
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->withPrice(3000)->withCount(3)->create();
        $other = MeetingPack::factory()->published()->create();
        $operation = (string) Str::ulid();
        $request = null;
        $called = 0;
        $client = $this->mock(StripeCheckoutClient::class);
        $client->shouldReceive('create')->twice()->andReturnUsing(function (array $parameters, string $key) use (&$request, &$called): Session {
            if (++$called === 1) {
                $request = [$parameters, $key];
                $this->assertSame(now()->addHours(2)->timestamp, $parameters['expires_at']);

                throw new StripeCheckoutException('result_unknown');
            }

            $this->assertSame($request, [$parameters, $key]);

            return $this->openSession();
        });
        $client->shouldReceive('retrieve')->once()->with('cs_test_start')->andReturn($this->openSession());

        $start = app(StartPurchaseAction::class);
        $this->assertTrue($this->assertReason('result_unknown', fn () => $start($buyer, $pack->id, 3000, 3, $operation))->canRetry);
        $this->assertSame(PaymentStatus::Pending, Payment::sole()->status);
        $this->assertNull(Payment::sole()->stripe_checkout_session_id);
        $this->travel(59)->minutes();
        config(['app.url' => 'https://changed.example.test', 'stripe.checkout_session_minutes' => 180]);
        $pack->update(['price' => 4000, 'status' => 'archived', 'name' => '変更後']);
        $buyer->update(['plan_expires_at' => now()->subDay()]);
        $this->assertReason('operation_conflict', fn () => $start($buyer, $pack->id, 4000, 3, $operation));
        $this->assertReason('operation_conflict', fn () => $start($buyer, $other->id, 3000, 3, $operation));
        $payment = $start($buyer, $pack->id, 3000, 3, $operation)->payment;
        $this->assertSame($payment->id, $start($buyer, $pack->id, 3000, 3, $operation)->payment->id);
        $buyer->update(['status' => 'graduated']);
        $this->assertReason('not_allowed', fn () => $start($buyer, $pack->id, 3000, 3, $operation));
        $this->assertSame(3000, $payment->amount);
        $this->assertNotSame('変更後', $payment->pack_name);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_a_rejected_request_and_retry_cutoff_do_not_turn_an_unresolved_purchase_into_failed(): void
    {
        $this->freezeSecond();
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $operation = (string) Str::ulid();
        $this->mock(StripeCheckoutClient::class)->shouldReceive('create')->once()
            ->andThrow(new StripeCheckoutException('request_rejected'));
        $start = fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, $operation);

        $this->assertFalse($this->assertReason('request_rejected', $start)->canRetry);
        $this->travel(60)->minutes();
        $this->assertFalse($this->assertReason('review_required', $start)->canRetry);
        $this->assertSame(PaymentStatus::Pending, Payment::sole()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_first_proven_rejection_fails_and_allows_a_new_operation(): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $client = $this->mock(StripeCheckoutClient::class);
        $client->shouldReceive('create')->once()->andReturnUsing(function () {
            $this->assertNotNull(Payment::sole()->checkout_only_attempt_started_at);

            throw new StripeCheckoutException('request_rejected', creationRejectedBeforeExecution: true);
        });
        $client->shouldReceive('create')->once()->andReturn($this->openSession());
        $start = app(StartPurchaseAction::class);

        $this->assertReason('creation_not_executed', fn () => $start($buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid()));
        $this->assertSame(PaymentStatus::Failed, Payment::sole()->status);
        $this->assertSame('checkout', $start($buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid())->destination);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_proven_rejection_after_an_uncertain_attempt_preserves_pending_and_parameters(): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $client = $this->mock(StripeCheckoutClient::class);
        $first = [];
        $client->shouldReceive('create')->once()->andReturnUsing(function ($parameters, $key) use (&$first) {
            $first = [$parameters, $key];

            throw new StripeCheckoutException('result_unknown');
        });
        $client->shouldReceive('create')->once()->andReturnUsing(function ($parameters, $key) use (&$first) {
            $this->assertNull(Payment::sole()->checkout_only_attempt_started_at);
            $this->assertSame($first, [$parameters, $key]);

            throw new StripeCheckoutException('request_rejected', creationRejectedBeforeExecution: true);
        });
        $operation = (string) Str::ulid();
        $start = fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, $operation);
        $this->assertReason('result_unknown', $start);
        $this->assertReason('request_rejected', $start);
        $this->assertSame(PaymentStatus::Pending, Payment::sole()->status);
        $this->assertSame(strtolower($operation), Payment::sole()->operation_id);
        $this->assertSame($first[0], Payment::sole()->checkout_parameters);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_late_rejection_cannot_overwrite_terminal_payment_or_a_started_retry(): void
    {
        $client = $this->mock(StripeCheckoutClient::class);
        foreach ([PaymentStatus::Completed, PaymentStatus::Refunded, null] as $outcome) {
            $buyer = $this->buyer();
            $pack = MeetingPack::factory()->published()->create();
            $operation = (string) Str::ulid();
            $start = fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, $operation);

            $client->shouldReceive('create')->once()->andReturnUsing(function () use ($buyer, $outcome, $start) {
                if ($outcome === null) {
                    $this->assertReason('result_unknown', $start);
                } else {
                    $buyer->payments()->sole()->update(['status' => $outcome]);
                }

                throw new StripeCheckoutException('request_rejected', creationRejectedBeforeExecution: true);
            });
            if ($outcome === null) {
                $client->shouldReceive('create')->once()->andThrow(new StripeCheckoutException('result_unknown'));
            }

            $this->assertReason('request_rejected', $start);
            $this->assertSame($outcome ?? PaymentStatus::Pending, $buyer->payments()->sole()->status);
        }
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_invalid_configuration_creates_no_purchase_and_wrong_or_missing_session_mode_never_redirects(): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $start = fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid());
        $client = $this->mock(StripeCheckoutClient::class);

        config(['stripe.mode' => 'live']);
        $this->assertReason('configuration', $start);
        $this->assertDatabaseCount('payments', 0);

        config(['stripe.mode' => 'test']);
        $client->shouldReceive('create')->once()->andReturn(Session::constructFrom(['id' => 'cs_wrong', 'livemode' => true]));
        $this->assertReason('session_mode_mismatch', $start);
        $this->assertNull(Payment::sole()->stripe_checkout_session_id);
        $this->assertSame(PaymentStatus::Pending, Payment::sole()->status);

        $stored = Payment::factory()->for($buyer)->create(['stripe_checkout_session_id' => 'cs_known']);
        $client->shouldReceive('retrieve')->with('cs_known')->once()->andReturn(Session::constructFrom(['id' => 'cs_known']));
        $this->assertReason('session_mode_mismatch', fn () => app(StartPurchaseAction::class)(
            $buyer, $stored->meeting_pack_id, $stored->amount, $stored->quantity, $stored->operation_id,
        ));
        $this->assertSame('cs_known', $stored->fresh()->stripe_checkout_session_id);
        $this->assertSame(PaymentStatus::Pending, $stored->fresh()->status);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_session_save_failure_can_recover_the_same_payment_with_the_same_stripe_request(): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $operation = (string) Str::ulid();
        $fail = true;
        Payment::updating(function (Payment $payment) use (&$fail): void {
            if ($fail && $payment->isDirty('stripe_checkout_session_id')) {
                $fail = false;

                throw new QueryException('mysql', 'UPDATE payments', [], new \RuntimeException('Simulated statement failure.'));
            }
        });

        $parameters = null;
        $this->mock(StripeCheckoutClient::class)->shouldReceive('create')->twice()
            ->andReturnUsing(function (array $args, string $key) use (&$parameters): Session {
                $parameters ??= [$args, $key];
                $this->assertSame($parameters, [$args, $key]);

                return $this->openSession();
            });

        $start = fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, $operation);
        $this->assertTrue($this->assertReason('session_save_failed', $start)->canRetry);
        $this->assertNull(Payment::sole()->stripe_checkout_session_id);
        $this->assertSame('cs_test_start', $start()->payment->stripe_checkout_session_id);
        $this->assertDatabaseCount('payments', 1);
    }

    #[DataProvider('earlyCompletionProvider')]
    #[Group('external-api')]
    #[Group('stripe')]
    public function test_session_save_does_not_overwrite_an_early_completion(string $storedId): void
    {
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $this->mock(StripeCheckoutClient::class)->shouldReceive('create')->once()
            ->andReturnUsing(function () use ($storedId): Session {
                Payment::sole()->update([
                    'status' => PaymentStatus::Completed,
                    'stripe_checkout_session_id' => $storedId,
                    'stripe_payment_intent_id' => 'pi_test_existing',
                ]);

                return $this->openSession();
            });
        $start = fn () => app(StartPurchaseAction::class)($buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid());

        if ($storedId === 'cs_test_start') {
            $this->assertSame('confirmation', $start()->destination);
        } else {
            $this->assertReason('session_mismatch', $start);
        }
        $this->assertSame(PaymentStatus::Completed, Payment::sole()->status);
        $this->assertSame($storedId, Payment::sole()->stripe_checkout_session_id);
        $this->assertSame('pi_test_existing', Payment::sole()->stripe_payment_intent_id);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public static function earlyCompletionProvider(): array
    {
        return [['cs_test_start'], ['cs_test_different']];
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_resume_checks_the_existing_sessions_payment_and_availability(): void
    {
        $buyer = $this->buyer();
        $payment = Payment::factory()->for($buyer)->create(['stripe_checkout_session_id' => 'cs_test_start']);
        $paid = Session::constructFrom(['livemode' => false, 'id' => 'cs_test_start', 'status' => 'complete', 'payment_status' => 'paid']);
        $expired = Session::constructFrom(['livemode' => false, 'id' => 'cs_test_start', 'status' => 'expired', 'payment_status' => 'unpaid']);
        $this->mock(StripeCheckoutClient::class)->shouldReceive('retrieve')->twice()->with('cs_test_start')->andReturn($paid, $expired);
        $start = fn () => app(StartPurchaseAction::class)($buyer, $payment->meeting_pack_id, $payment->amount, $payment->quantity, $payment->operation_id);

        $this->assertSame('confirmation', $start()->destination);
        $this->assertSame('unavailable', $start()->destination);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_session_bound_to_another_payment_is_reported_without_enabling_retry(): void
    {
        $other = Payment::factory()->create(['stripe_checkout_session_id' => 'cs_test_start']);
        $buyer = $this->buyer();
        $pack = MeetingPack::factory()->published()->create();
        $this->mock(StripeCheckoutClient::class)->shouldReceive('create')->once()->andReturn($this->openSession());

        $failure = $this->assertReason('session_mismatch', fn () => app(StartPurchaseAction::class)(
            $buyer, $pack->id, $pack->price, $pack->meeting_count, (string) Str::ulid(),
        ));
        $this->assertFalse($failure->canRetry);
        $this->assertNull($buyer->payments()->sole()->stripe_checkout_session_id);
        $this->assertSame('cs_test_start', $other->fresh()->stripe_checkout_session_id);
    }

    private function assertReason(string $reason, callable $operation): PurchaseStartException
    {
        try {
            $operation();
        } catch (PurchaseStartException $exception) {
            $this->assertSame($reason, $exception->reason);

            return $exception;
        }

        $this->fail('Expected a purchase start exception.');
    }

    private function buyer(array $attributes = []): User
    {
        $buyer = User::factory()->student()->inProgress()->create($attributes + [
            'plan_started_at' => now()->subDay(),
            'plan_expires_at' => null,
            'max_meetings' => 0,
        ]);
        Enrollment::factory()->for($buyer)->create();

        return $buyer;
    }

    private function openSession(string $id = 'cs_test_start'): Session
    {
        return Session::constructFrom([
            'livemode' => false,
            'id' => $id,
            'status' => 'open',
            'payment_status' => 'unpaid',
            'expires_at' => now()->addHour()->timestamp,
            'url' => 'https://checkout.stripe.com/c/pay/test',
        ]);
    }
}
