<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\StripeWebhookResult;
use App\Exceptions\MeetingQuota\StripeCheckoutException;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeCheckoutClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Stripe\Checkout\Session;
use Stripe\Event;
use Throwable;

final class ConfirmPurchaseAction
{
    public function __construct(private readonly StripeCheckoutClient $checkout) {}

    public function __invoke(Event $event): StripeWebhookResult
    {
        $type = $event->type ?? null;
        if (! in_array($type, ['checkout.session.completed', 'checkout.session.expired'], true)) {
            return StripeWebhookResult::Ignored;
        }

        $session = $event->data->object ?? null;
        if (! $session instanceof Session || ($session->object ?? null) !== 'checkout.session'
            || ! is_int($event->created ?? null) || $event->created < 1) {
            return StripeWebhookResult::InvalidPayload;
        }

        try {
            $mode = config('stripe.mode');
            if (! in_array($mode, ['test', 'live'], true)) {
                throw new RuntimeException('Invalid Stripe mode.');
            }
            $live = $mode === 'live';
            if (($event->livemode ?? null) !== $live || ($session->livemode ?? null) !== $live) {
                return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'livemode');
            }

            $id = $session->metadata->payment_id ?? null;
            if (! is_string($id) || ! Str::isUlid($id)) {
                return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'payment_id');
            }

            $userId = Payment::query()->whereKey($id)->value('user_id');
            if ($userId === null) {
                return $this->review(StripeWebhookResult::PurchaseNotFound, $event, $session, 'payment_missing');
            }

            $result = $this->apply($event, $session, $userId);
            if ($result !== null) {
                return $result;
            }

            // Failed状態を戻す場合だけ、ロックを解放して現在の決済状態を問い合わせる。
            $confirmed = $this->checkout->retrieve($session->id);

            return $this->apply($event, $session, $userId, $confirmed)
                ?? StripeWebhookResult::RetryableFailure;
        } catch (UniqueConstraintViolationException $exception) {
            if (preg_match("/ for key '(?:(?:payments|meeting_quota_transactions)\\.)?(?:payments_stripe_(?:session|intent)_unique|meeting_quota_payment_unique)'\\z/", $exception->errorInfo[2] ?? '') === 1) {
                return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'unique_constraint');
            }

            return $this->retry($event, $session, $exception);
        } catch (Throwable $exception) {
            return $this->retry($event, $session, $exception);
        }
    }

    private function apply(Event $event, Session $session, string $userId, ?Session $confirmed = null): ?StripeWebhookResult
    {
        return DB::transaction(function () use ($event, $session, $userId, $confirmed): ?StripeWebhookResult {
            $user = User::withTrashed()->lockForUpdate()->find($userId);
            $payment = Payment::query()->lockForUpdate()->find($session->metadata->payment_id);
            if ($payment === null || $user === null || $payment->user_id !== $user->id) {
                return $this->review(StripeWebhookResult::PurchaseNotFound, $event, $session, 'payment_or_owner_missing');
            }

            $mismatch = $this->mismatch($payment, $session);
            if ($mismatch !== null) {
                return $this->review(StripeWebhookResult::Mismatch, $event, $session, $mismatch);
            }

            if ($payment->status === PaymentStatus::Completed) {
                $ledger = $payment->quotaTransaction()->lockForUpdate()->first();
                if (($session->payment_status ?? null) === 'paid' && ! $this->isPaid($session)) {
                    return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'payment_state');
                }
                if ($ledger === null || $ledger->type !== MeetingQuotaTransactionType::Purchased
                    || $ledger->user_id !== $payment->user_id || $ledger->amount !== $payment->quantity
                    || $payment->stripe_checkout_session_id === null || $payment->stripe_payment_intent_id === null
                    || $payment->paid_at === null) {
                    return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'completed_purchase_inconsistent');
                }

                return StripeWebhookResult::Duplicate;
            }
            if ($payment->status === PaymentStatus::Refunded) {
                return StripeWebhookResult::Ignored;
            }
            // 受講生・購入行で確定処理を直列化し、台帳INSERTの一意制約でも重複を拒否する。
            // 未作成の台帳をロック付きで検索すると、別受講生の台帳INSERTまでギャップロックで待機する。
            if ($payment->quotaTransaction()->exists()) {
                return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'ledger_exists_before_completion');
            }

            $paid = $session->payment_status ?? null;
            $status = $session->status ?? null;
            if ($event->type === 'checkout.session.expired') {
                if ($status !== 'expired' || $paid !== 'unpaid') {
                    return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'expiry_state');
                }
                if ($payment->status === PaymentStatus::Failed) {
                    return StripeWebhookResult::Duplicate;
                }

                $this->savePayment($payment, $session, PaymentStatus::Failed);

                return StripeWebhookResult::Expired;
            }
            if ($paid === 'unpaid' && $status === 'complete') {
                return StripeWebhookResult::Ignored;
            }
            if (! $this->isPaid($session)) {
                return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'payment_state');
            }

            if ($payment->status === PaymentStatus::Failed) {
                if ($confirmed === null) {
                    return null;
                }
                if ($this->mismatch($payment, $confirmed) !== null || ! $this->isPaid($confirmed)
                    || ($confirmed->livemode ?? null) !== $event->livemode
                    || $confirmed->id !== $session->id || $confirmed->payment_intent !== $session->payment_intent) {
                    return $this->review(StripeWebhookResult::Mismatch, $event, $session, 'failed_purchase_confirmation');
                }
            }

            $transaction = $payment->quotaTransaction()->create([
                'user_id' => $payment->user_id,
                'type' => MeetingQuotaTransactionType::Purchased,
                'amount' => $payment->quantity,
                'occurred_at' => now(),
            ]);
            if (! $transaction->exists) {
                throw new RuntimeException('Purchase ledger insert was cancelled.');
            }

            $payment->paid_at = Carbon::createFromTimestampUTC($event->created);
            $this->savePayment($payment, $session, PaymentStatus::Completed);

            return StripeWebhookResult::Completed;
        });
    }

    private function mismatch(Payment $payment, Session $session): ?string
    {
        $snapshot = $payment->checkout_parameters;
        $line = $snapshot['line_items'][0] ?? [];
        $expected = [
            'metadata.payment_id' => [$payment->id, $session->metadata->payment_id ?? null, $snapshot['metadata']['payment_id'] ?? null],
            'metadata.user_id' => [$payment->user_id, $session->metadata->user_id ?? null, $snapshot['metadata']['user_id'] ?? null],
            'client_reference_id' => [$payment->id, $session->client_reference_id ?? null, $snapshot['client_reference_id'] ?? null],
            'amount_total' => [$payment->amount, $session->amount_total ?? null, $line['price_data']['unit_amount'] ?? null],
            'currency' => ['jpy', $session->currency ?? null, $line['price_data']['currency'] ?? null, $payment->currency],
            'mode' => ['payment', $session->mode ?? null, $snapshot['mode'] ?? null],
            'payment_method_types' => [['card'], $session->payment_method_types ?? null, $snapshot['payment_method_types'] ?? null],
        ];

        foreach ($expected as $field => $values) {
            $value = array_shift($values);
            foreach ($values as $source) {
                if ($value !== $source) {
                    return $field;
                }
            }
        }

        if (count($snapshot['line_items'] ?? []) !== 1 || ($line['quantity'] ?? null) !== 1
            || $payment->amount <= 0 || $payment->quantity < 1 || $payment->quantity > 100) {
            return 'purchase_snapshot';
        }
        if (! $this->hasStripeId($session->id ?? null, 'cs_')
            || ($payment->stripe_checkout_session_id !== null && $payment->stripe_checkout_session_id !== $session->id)) {
            return 'session_id';
        }
        $intent = $session->payment_intent ?? null;
        if ($intent !== null && (! $this->hasStripeId($intent, 'pi_')
            || ($payment->stripe_payment_intent_id !== null && $payment->stripe_payment_intent_id !== $intent))) {
            return 'payment_intent';
        }

        return null;
    }

    private function isPaid(Session $session): bool
    {
        return ($session->status ?? null) === 'complete'
            && ($session->payment_status ?? null) === 'paid'
            && $this->hasStripeId($session->payment_intent ?? null, 'pi_');
    }

    private function savePayment(Payment $payment, Session $session, PaymentStatus $status): void
    {
        $payment->stripe_checkout_session_id ??= $session->id;
        $payment->stripe_payment_intent_id ??= $session->payment_intent ?? null;
        $payment->status = $status;
        if (! $payment->save()) {
            throw new RuntimeException('Purchase update was cancelled.');
        }
    }

    private function hasStripeId(mixed $id, string $prefix): bool
    {
        return is_string($id) && strlen($id) <= 255 && preg_match('/\A'.$prefix.'[a-zA-Z0-9_]+\z/', $id) === 1;
    }

    private function review(StripeWebhookResult $result, Event $event, Session $session, string $reason): StripeWebhookResult
    {
        try {
            Log::warning('Stripe Checkout webhook requires review.', $this->context($event, $session) + ['reason' => $reason]);
        } catch (Throwable) {
            return StripeWebhookResult::RetryableFailure;
        }

        return $result;
    }

    private function retry(Event $event, Session $session, Throwable $exception): StripeWebhookResult
    {
        try {
            Log::warning('Stripe Checkout webhook awaits retry.', $this->context($event, $session) + [
                'exception' => $exception::class,
                'reason' => $exception instanceof StripeCheckoutException ? $exception->reason : 'processing_failed',
            ]);
        } catch (Throwable) {
            // The HTTP integration must still request a retry if logging is unavailable.
        }

        return StripeWebhookResult::RetryableFailure;
    }

    private function context(Event $event, Session $session): array
    {
        $id = $session->metadata->payment_id ?? null;
        $userId = $session->metadata->user_id ?? null;

        return [
            'event_id' => $this->hasStripeId($event->id ?? null, 'evt_') ? $event->id : null,
            'event_type' => $event->type,
            'payment_id' => is_string($id) && Str::isUlid($id) ? $id : null,
            'user_id' => is_string($userId) && Str::isUlid($userId) ? $userId : null,
            'session_id' => $this->hasStripeId($session->id ?? null, 'cs_') ? $session->id : null,
            'payment_intent_id' => $this->hasStripeId($session->payment_intent ?? null, 'pi_') ? $session->payment_intent : null,
        ];
    }
}
