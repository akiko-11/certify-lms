<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\MeetingQuota\PurchaseStartException;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\Services\StripeCheckoutClient;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\MeetingQuota\HandleStripeWebhookAction;
use App\UseCases\MeetingQuota\StartPurchaseAction;
use App\UseCases\Plan\ExtendCourseAction;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Checkout\Session;
use Tests\CreatesApplication;

final class PurchaseConcurrencyWorker
{
    use CreatesApplication;

    public const SECRET = 'whsec_purchase_concurrency_fixture';

    public function run(array $work): void
    {
        $app = $this->createApplication();
        $session = DB::selectOne('SELECT CONNECTION_ID() AS id, DATABASE() AS db, CURRENT_USER() AS account, @@transaction_isolation AS isolation_level');
        if (! $app->environment('testing') || $session->db !== 'testing' || $session->account !== 'certify_lms_test@%'
            || $session->isolation_level !== 'REPEATABLE-READ') {
            throw new RuntimeException('Unexpected concurrency test connection.');
        }

        config(['stripe.secret_key' => 'sk_test_fixture', 'stripe.webhook_secret' => self::SECRET, 'stripe.mode' => 'test']);
        $app->instance(StripeCheckoutClient::class, new class($work['session'] ?? null) extends StripeCheckoutClient
        {
            public function __construct(private readonly ?string $sessionId) {}

            public function create(array $parameters, string $idempotencyKey): Session
            {
                if ($this->sessionId === null || DB::transactionLevel() !== 0) {
                    throw new RuntimeException('Unexpected Checkout creation.');
                }

                echo "stripe_response_ready\n";
                if (trim((string) fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Checkout response was not released.');
                }

                return PurchaseConcurrencyWorker::session($this->sessionId);
            }

            public function retrieve(string $sessionId): Session
            {
                throw new RuntimeException('Unexpected Stripe retrieval.');
            }
        });

        Log::listen(static function (MessageLogged $event): void {
            if ($event->message === 'Stripe Checkout webhook awaits retry.') {
                echo 'failure='.($event->context['exception'] ?? 'unknown')."\n";
            }
        });

        DB::statement('SET SESSION innodb_lock_wait_timeout = '.(isset($work['timeout']) ? 2 : 12));
        echo "connection={$session->id}\n";

        try {
            if (isset($work['deadlock_peer'])) {
                DB::beginTransaction();
                User::query()->lockForUpdate()->findOrFail($work['deadlock_peer']);
            }

            if (isset($work['snapshot'])) {
                DB::beginTransaction();
                $student = User::findOrFail($work['snapshot']);
                echo 'snapshot_before='.app(MeetingQuotaService::class)->remaining($student)."\n";
            }

            try {
                $result = match ($work['action']) {
                    'webhook' => app(HandleStripeWebhookAction::class)(...self::notification(
                        Payment::findOrFail($work['payment']), $work['event'], $work['created'], $work['session'],
                    ))->value,
                    'start' => app(StartPurchaseAction::class)(
                        User::findOrFail($work['user']), $work['pack'], $work['amount'], $work['quantity'], $work['operation'],
                    )->destination,
                    'reserve' => app(StoreAction::class)(
                        Enrollment::findOrFail($work['enrollment']), Carbon::parse($work['slot']), '並行処理の検証',
                    )->status->value,
                    'cancel' => $this->cancel($work['meeting'], $work['user']),
                    'extend' => (string) app(ExtendCourseAction::class)(
                        User::findOrFail($work['user']), Plan::findOrFail($work['plan']),
                    )->max_meetings,
                };
            } catch (InsufficientMeetingQuotaException $exception) {
                $result = (string) $exception->getStatusCode();
            } catch (PurchaseStartException $exception) {
                $result = $exception->reason;
            }

            if (isset($student)) {
                echo 'snapshot_after='.app(MeetingQuotaService::class)->remaining(User::findOrFail($student->id))."\n";
                DB::commit();
            }
            echo "result={$result}\n";
        } finally {
            DB::rollBack(0);
            DB::disconnect();
        }
    }

    private function cancel(string $meetingId, string $userId): string
    {
        app(CancelAction::class)(Meeting::findOrFail($meetingId), User::findOrFail($userId));

        return Meeting::findOrFail($meetingId)->status->value;
    }

    public static function notification(Payment $payment, string $event, int $created, string $session): array
    {
        $body = json_encode([
            'id' => $event,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'created' => $created,
            'data' => ['object' => [
                'id' => $session,
                'object' => 'checkout.session',
                'livemode' => false,
                'mode' => 'payment',
                'status' => 'complete',
                'payment_status' => 'paid',
                'payment_method_types' => ['card'],
                'amount_total' => $payment->amount,
                'currency' => $payment->currency,
                'payment_intent' => 'pi_'.$session,
                'client_reference_id' => $payment->checkout_parameters['client_reference_id'],
                'metadata' => $payment->checkout_parameters['metadata'],
            ]],
        ], JSON_THROW_ON_ERROR);
        $time = time();

        return [$body, 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, self::SECRET)];
    }

    public static function session(string $id): Session
    {
        return Session::constructFrom([
            'livemode' => false,
            'id' => $id,
            'object' => 'checkout.session',
            'status' => 'open',
            'payment_status' => 'unpaid',
            'expires_at' => now()->addHour()->timestamp,
            'url' => 'https://checkout.stripe.com/c/pay/fixture',
        ]);
    }
}
