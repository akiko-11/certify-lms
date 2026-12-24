<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\StripeWebhookResult;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\Services\StripeCheckoutClient;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\MeetingQuota\HandleStripeWebhookAction;
use App\UseCases\MeetingQuota\StartPurchaseAction;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\ClearsNotificationFixtures;
use Tests\Support\PurchaseConcurrencyWorker;
use Tests\TestCase;

#[Group('external-api')]
#[Group('stripe')]
class PurchaseConcurrencyTest extends TestCase
{
    use ClearsNotificationFixtures, DatabaseMigrations {
        ClearsNotificationFixtures::afterRefreshingDatabase insteadof DatabaseMigrations;
    }

    private array $workers = [];

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::selectOne('SELECT DATABASE() AS name, CURRENT_USER() AS account, VERSION() AS version, @@transaction_isolation AS isolation_level');
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('testing', $db->name);
        $this->assertSame('certify_lms_test@%', $db->account);
        $this->assertStringStartsWith('8.4.', $db->version);
        $this->assertSame('REPEATABLE-READ', $db->isolation_level);
        $this->assertSame(0, DB::transactionLevel());
        config(['stripe.secret_key' => 'sk_test_fixture', 'stripe.webhook_secret' => PurchaseConcurrencyWorker::SECRET, 'stripe.mode' => 'test']);
    }

    protected function tearDown(): void
    {
        try {
            DB::rollBack(0);
            foreach ($this->workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_signed_checkout_flow_and_replay(): void
    {
        $buyer = $this->buyer();
        Enrollment::factory()->for($buyer)->learning()->create();
        $pack = MeetingPack::factory()->published()->withCount(3)->withPrice(3000)->create();
        $this->mock(StripeCheckoutClient::class)->shouldReceive('create')->once()
            ->andReturnUsing(function () {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame(PaymentStatus::Pending, Payment::sole()->status);

                return PurchaseConcurrencyWorker::session('cs_integrated');
            });

        $result = app(StartPurchaseAction::class)($buyer, $pack->id, 3000, 3, (string) Str::ulid());
        $this->assertSame('checkout', $result->destination);
        $this->assertSame('cs_integrated', $result->payment->stripe_checkout_session_id);
        $this->assertSame(StripeWebhookResult::Completed, $this->confirm($result->payment, 'cs_integrated'));
        $this->assertSame(StripeWebhookResult::Duplicate, $this->confirm($result->payment, 'cs_integrated'));
        $this->assertPurchase($result->payment, 'cs_integrated', 1800000000);
        $this->assertSame(3, $this->remaining($buyer));
    }

    public function test_simultaneous_webhooks_for_the_same_and_different_purchases(): void
    {
        $buyer = $this->buyer();
        $payment = $this->payment($buyer, 3);
        foreach (['evt_first', 'evt_distinct'] as $event) {
            // Each race starts with a fresh pending row, including for the different-event case.
            $payment = $event === 'evt_first' ? $payment : $this->payment($buyer, 2);
            $session = 'cs_'.$event;
            $created = $event === 'evt_first' ? 1800000000 : 1800000001;
            $output = $this->overlap(
                fn () => $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, $session)),
                $this->webhookWork($payment, $session, $event, $created),
            );
            $this->assertStringContainsString("result=duplicate\n", $output);
            $this->assertPurchase($payment, $session, 1800000000);
        }

        $first = $this->payment($buyer, 4);
        $second = $this->payment($buyer, 5);
        $output = $this->overlap(
            fn () => $this->assertSame(StripeWebhookResult::Completed, $this->confirm($first, 'cs_distinct_1')),
            $this->webhookWork($second, 'cs_distinct_2'),
        );
        $this->assertStringContainsString("result=completed\n", $output);
        $this->assertPurchase($first, 'cs_distinct_1', 1800000000);
        $this->assertPurchase($second, 'cs_distinct_2', 1800000000);
        $this->assertSame(14, $this->remaining($buyer));
    }

    public function test_session_save_waits_for_the_webhook_and_preserves_its_identifiers(): void
    {
        $buyer = $this->buyer();
        Enrollment::factory()->for($buyer)->learning()->create();
        $pack = MeetingPack::factory()->published()->withCount(3)->withPrice(3000)->create();

        foreach ([true, false] as $matching) {
            $operation = (string) Str::ulid();
            $session = $matching ? 'cs_race_same' : 'cs_race_actual';
            $input = new InputStream;
            $worker = $this->worker([
                'action' => 'start', 'user' => $buyer->id, 'pack' => $pack->id,
                'amount' => 3000, 'quantity' => 3, 'operation' => $operation,
                'session' => $matching ? $session : 'cs_race_conflict',
            ], $input);
            try {
                $worker->start();
                $this->await(fn () => str_contains($worker->getOutput(), "stripe_response_ready\n"), 'Checkout response did not pause.');
                $payment = $buyer->payments()->where('operation_id', $operation)->firstOrFail();
                $this->assertNull($payment->stripe_checkout_session_id);
                DB::beginTransaction();
                $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, $session));
                $input->write("release\n");
                $input->close();
                $this->waitForUserLock($worker);
                DB::commit();
                $this->assertStringContainsString($matching ? "result=confirmation\n" : "result=session_mismatch\n", $this->finish($worker));
                $this->assertPurchase($payment, $session, 1800000000);
            } finally {
                $input->close();
                DB::rollBack(0);
                $worker->stop(1);
            }
        }
        $this->assertSame(6, $this->remaining($buyer));
    }

    public function test_reservation_reads_current_quota_after_an_older_snapshot_and_serializes_consumption(): void
    {
        // The parent owns the new grant; the worker opens its snapshot before the commit.
        $buyer = $this->buyer();
        [$enrollment, $slot] = $this->booking($buyer);
        $payment = $this->payment($buyer, 1);
        $output = $this->overlap(
            fn () => $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, 'cs_before_booking')),
            $this->bookingWork($enrollment, $slot) + ['snapshot' => $buyer->id],
        );
        $this->assertStringContainsString("snapshot_before=0\n", $output);
        $this->assertStringContainsString("snapshot_after=-1\n", $output);
        $this->assertStringContainsString("result=reserved\n", $output);
        $this->assertSame(0, $this->remaining($buyer));
        $this->assertPurchase($payment, 'cs_before_booking', 1800000000);

        // When the reservation checks a balance of zero first, a later purchase cannot undo the rejection.
        $buyer = $this->buyer();
        [$enrollment, $slot] = $this->booking($buyer);
        $payment = $this->payment($buyer, 1);
        $output = $this->overlap(function () use ($enrollment, $slot): void {
            User::query()->lockForUpdate()->findOrFail($enrollment->user_id);
            try {
                app(StoreAction::class)($enrollment, $slot, '追加購入前の残数不足予約');
                $this->fail('Expected the reservation to reject an empty balance.');
            } catch (InsufficientMeetingQuotaException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }, $this->webhookWork($payment, 'cs_after_zero_balance'));
        $this->assertStringContainsString("result=completed\n", $output);
        $this->assertSame(0, Meeting::where('student_id', $buyer->id)->count());
        $this->assertSame(1, $this->remaining($buyer));

        // The reservation owns the lock first and spends the existing unit before the purchase.
        $buyer = $this->buyer(1);
        [$enrollment, $slot] = $this->booking($buyer);
        $payment = $this->payment($buyer, 2);
        $output = $this->overlap(
            fn () => app(StoreAction::class)($enrollment, $slot, '購入より先の予約'),
            $this->webhookWork($payment, 'cs_after_booking'),
        );
        $this->assertStringContainsString("result=completed\n", $output);
        $this->assertSame(2, $this->remaining($buyer));
        $this->assertPurchase($payment, 'cs_after_booking', 1800000000);

        $buyer = $this->buyer(1);
        [$enrollment, $slot] = $this->booking($buyer);
        $output = $this->overlap(
            fn () => app(StoreAction::class)($enrollment, $slot, '残数1の先着予約'),
            $this->bookingWork($enrollment, $slot->copy()->addHour()) + ['snapshot' => $buyer->id],
        );
        $this->assertStringContainsString("snapshot_before=1\n", $output);
        $this->assertStringContainsString("result=409\n", $output);
        $this->assertSame(1, Meeting::where('student_id', $buyer->id)->count());
        $this->assertSame(1, $buyer->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Consumed)->count());
        $this->assertSame(0, $this->remaining($buyer));
    }

    public function test_cancel_and_extension_each_preserve_the_purchase_and_final_balance(): void
    {
        $buyer = $this->buyer(1);
        [$enrollment, $slot] = $this->booking($buyer);
        $meeting = app(StoreAction::class)($enrollment, $slot, '取り消す予約');
        $payment = $this->payment($buyer, 2);
        $output = $this->overlap(
            fn () => $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, 'cs_cancel')),
            ['action' => 'cancel', 'meeting' => $meeting->id, 'user' => $buyer->id],
        );
        $this->assertStringContainsString("result=canceled\n", $output);
        $this->assertSame('canceled', $meeting->fresh()->status->value);
        $this->assertSame(1, $buyer->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Refunded)->count());
        $this->assertSame(3, $this->remaining($buyer));
        $this->assertPurchase($payment, 'cs_cancel', 1800000000);

        $buyer = $this->buyer(1);
        $payment = $this->payment($buyer, 2);
        $plan = Plan::factory()->published()->create(['default_meeting_quota' => 4, 'duration_days' => 30]);
        $output = $this->overlap(
            fn () => $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, 'cs_extend')),
            ['action' => 'extend', 'plan' => $plan->id, 'user' => $buyer->id],
        );
        $this->assertStringContainsString("result=5\n", $output);
        $this->assertSame(5, $buyer->fresh()->max_meetings);
        $this->assertSame(1, $buyer->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::GrantedInitial)->count());
        $this->assertSame(7, $this->remaining($buyer));
        $this->assertPurchase($payment, 'cs_extend', 1800000000);
    }

    public function test_real_lock_timeout_is_retryable_and_another_student_can_make_progress(): void
    {
        $buyer = $this->buyer();
        $payment = $this->payment($buyer, 2);
        $other = $this->buyer(1);
        [$enrollment, $slot] = $this->booking($other);

        DB::beginTransaction();
        try {
            User::query()->lockForUpdate()->findOrFail($buyer->id);
            $waiting = $this->worker($this->webhookWork($payment, 'cs_timeout') + ['timeout' => true]);
            $waiting->start();
            $this->waitForUserLock($waiting);
            $this->assertStringContainsString("result=retryable_failure\n", $this->finish($waiting));
            $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
            $this->assertNull($payment->fresh()->paid_at);
            $this->assertNull($payment->fresh()->stripe_checkout_session_id);
            $this->assertFalse($payment->quotaTransaction()->exists());
        } finally {
            DB::rollBack(0);
        }

        // Keep the purchase and its ledger insert uncommitted while a different student consumes a unit.
        DB::beginTransaction();
        try {
            $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, 'cs_timeout'));
            $separate = $this->worker($this->bookingWork($enrollment, $slot));
            $separate->start();
            $this->assertStringContainsString("result=reserved\n", $this->finish($separate));
            DB::commit();
        } finally {
            DB::rollBack(0);
        }
        $this->assertSame(StripeWebhookResult::Duplicate, $this->confirm($payment, 'cs_timeout'));
        $this->assertSame(2, $this->remaining($buyer));
        $this->assertSame(0, $this->remaining($other));
        $this->assertPurchase($payment, 'cs_timeout', 1800000000);

        $query = DB::table('meeting_quota_transactions')
            ->forceIndex('meeting_quota_transactions_user_id_occurred_at_index')
            ->select('amount')->where('user_id', $other->id)
            ->whereIn('type', ['consumed', 'refunded', 'purchased', 'admin_grant'])->lockForUpdate();
        $plan = DB::selectOne('EXPLAIN '.$query->toSql(), $query->getBindings());
        $this->assertSame('meeting_quota_transactions_user_id_occurred_at_index', $plan->key);
    }

    public function test_deadlock_victim_returns_retryable_and_the_same_event_can_be_replayed(): void
    {
        $buyer = $this->buyer();
        $peer = $this->buyer();
        $payment = $this->payment($buyer, 2);
        DB::beginTransaction();
        try {
            User::query()->lockForUpdate()->findOrFail($buyer->id);
            // Give the parent more undo work so InnoDB selects the worker as the deadlock victim.
            MeetingQuotaTransaction::factory()->count(10)->for($buyer)->grantedInitial()->create();
            $worker = $this->worker($this->webhookWork($payment, 'cs_deadlock') + ['deadlock_peer' => $peer->id]);
            $worker->start();
            $this->waitForUserLock($worker);
            // The worker holds the peer row while it waits for the buyer row. Close the cycle intentionally.
            User::query()->lockForUpdate()->findOrFail($peer->id);
            $output = $this->finish($worker);
            $this->assertStringContainsString("result=retryable_failure\n", $output);
            $this->assertStringContainsString('failure='.DeadlockException::class, $output);
        } finally {
            DB::rollBack(0);
        }

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->stripe_checkout_session_id);
        $this->assertFalse($payment->quotaTransaction()->exists());
        $this->assertSame(StripeWebhookResult::Completed, $this->confirm($payment, 'cs_deadlock'));
        $this->assertSame(StripeWebhookResult::Duplicate, $this->confirm($payment, 'cs_deadlock'));
        $this->assertPurchase($payment, 'cs_deadlock', 1800000000);
    }

    private function overlap(callable $first, array $work): string
    {
        DB::beginTransaction();
        try {
            $first();
            $worker = $this->worker($work);
            $worker->start();
            $this->waitForUserLock($worker);
            DB::commit();

            return $this->finish($worker);
        } finally {
            DB::rollBack(0);
        }
    }

    private function worker(array $work, ?InputStream $input = null): Process
    {
        $worker = new Process([
            PHP_BINARY,
            '-r',
            'require "vendor/autoload.php"; (new Tests\Support\PurchaseConcurrencyWorker)->run(json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR));',
            json_encode($work, JSON_THROW_ON_ERROR),
        ], base_path(), [
            'APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'MAIL_MAILER' => 'array',
            'SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array',
        ], $input, 18);
        $this->workers[] = $worker;

        return $worker;
    }

    private function waitForUserLock(Process $worker): void
    {
        $ourId = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $this->await(function () use ($worker, $ourId): bool {
            if (! $worker->isRunning() || ! preg_match('/^connection=(\d+)$/m', $worker->getOutput(), $connection)) {
                return false;
            }
            $this->assertNotSame((int) $ourId, (int) $connection[1]);
            foreach (DB::select('SHOW FULL PROCESSLIST') as $session) {
                if ((int) $session->Id === (int) $connection[1] && $session->db === 'testing'
                    && str_contains($session->Info ?? '', 'from `users`')
                    && str_ends_with($session->Info ?? '', 'for update')
                    && (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_current_waits'")->Value > 0) {
                    return true;
                }
            }

            return false;
        }, 'Expected the independent worker to wait for the locked student row.');
    }

    private function await(callable $condition, string $failure): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            if ($condition()) {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        $this->fail($failure);
    }

    private function finish(Process $worker): string
    {
        $worker->wait();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().' '.$worker->getOutput());

        return $worker->getOutput();
    }

    private function webhookWork(Payment $payment, string $session, string $event = 'evt_first', int $created = 1800000000): array
    {
        return ['action' => 'webhook', 'payment' => $payment->id, 'session' => $session, 'event' => $event, 'created' => $created];
    }

    private function bookingWork(Enrollment $enrollment, Carbon $slot): array
    {
        return ['action' => 'reserve', 'enrollment' => $enrollment->id, 'slot' => $slot->toDateTimeString()];
    }

    private function buyer(int $quota = 0): User
    {
        return User::factory()->student()->inProgress()->create(['max_meetings' => $quota, 'plan_started_at' => now()->subDay()]);
    }

    private function booking(User $buyer): array
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '13:00:00')->create();

        return [
            Enrollment::factory()->for($certification)->for($buyer)->learning()->create(),
            now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0),
        ];
    }

    private function payment(User $buyer, int $quantity): Payment
    {
        $payment = Payment::factory()->for($buyer)->create(['quantity' => $quantity]);
        $payment->checkout_parameters = [
            'mode' => 'payment', 'payment_method_types' => ['card'],
            'client_reference_id' => $payment->id,
            'metadata' => ['payment_id' => $payment->id, 'user_id' => $buyer->id],
            'line_items' => [['quantity' => 1, 'price_data' => ['unit_amount' => $payment->amount, 'currency' => 'jpy']]],
        ];
        $payment->save();

        return $payment;
    }

    private function confirm(Payment $payment, string $session): StripeWebhookResult
    {
        return app(HandleStripeWebhookAction::class)(...PurchaseConcurrencyWorker::notification($payment, 'evt_first', 1800000000, $session));
    }

    private function remaining(User $buyer): int
    {
        return app(MeetingQuotaService::class)->remaining($buyer->fresh());
    }

    private function assertPurchase(Payment $payment, string $session, int $paidAt): void
    {
        $payment->refresh();
        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertSame($session, $payment->stripe_checkout_session_id);
        $this->assertSame('pi_'.$session, $payment->stripe_payment_intent_id);
        $this->assertSame($paidAt, $payment->paid_at->timestamp);
        $ledger = MeetingQuotaTransaction::query()->where('related_payment_id', $payment->id)->sole();
        $this->assertSame(MeetingQuotaTransactionType::Purchased, $ledger->type);
        $this->assertSame($payment->quantity, $ledger->amount);
        $this->assertSame($payment->user_id, $ledger->user_id);
    }
}
