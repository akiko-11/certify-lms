<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\MeetingQuota\PurchaseStartException;
use App\Exceptions\MeetingQuota\StripeCheckoutException;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingPackSale;
use App\Services\PlanExpirationService;
use App\Services\StripeCheckoutClient;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;

final class StartPurchaseAction
{
    public function __construct(
        private readonly PlanExpirationService $expiration,
        private readonly MeetingPackSale $sale,
        private readonly StripeCheckoutClient $checkout,
    ) {}

    public function __invoke(
        User $buyer,
        string $packId,
        int $displayAmount,
        int $displayQuantity,
        string $operationId,
    ): PurchaseStartResult {
        if (! Str::isUlid($operationId) || ! Str::isUlid($packId)) {
            throw new PurchaseStartException('invalid_input', '購入情報を確認し、パックを選び直してください。');
        }

        $packId = strtolower($packId);
        $operationId = strtolower($operationId);

        [$payment, $firstAttempt] = DB::transaction(function () use ($buyer, $packId, $displayAmount, $displayQuantity, $operationId): array {
            $currentBuyer = User::query()->lockForUpdate()->find($buyer->id);
            if ($currentBuyer === null || $currentBuyer->role !== UserRole::Student
                || $currentBuyer->status !== UserStatus::InProgress) {
                throw new PurchaseStartException('not_allowed', '学習中の受講生のみ購入できます。');
            }

            $existing = $currentBuyer->payments()->where('operation_id', $operationId)->lockForUpdate()->first();
            if ($existing !== null) {
                if (strtolower($existing->meeting_pack_id) !== $packId || $existing->amount !== $displayAmount
                    || $existing->quantity !== $displayQuantity) {
                    throw new PurchaseStartException('operation_conflict', '元の購入操作と内容が異なります。', $operationId);
                }

                if ($existing->status === PaymentStatus::Pending && $existing->stripe_checkout_session_id === null
                    && $existing->checkout_only_attempt_started_at !== null) {
                    // A second caller can no longer establish that just one request was sent.
                    $existing->checkout_only_attempt_started_at = null;
                    $existing->save();
                }

                return [$existing, false];
            }

            if ($currentBuyer->plan_started_at === null || $currentBuyer->plan_started_at->isFuture()
                || $this->expiration->isExpired($currentBuyer) || ! $currentBuyer->enrollments()->learning()->exists()) {
                throw new PurchaseStartException('not_eligible', '有効な受講期間内で、学習中の資格が必要です。');
            }

            $pack = MeetingPack::query()->lockForUpdate()->find($packId);
            if ($pack === null || ! $this->sale->canSell($pack)) {
                throw new PurchaseStartException('pack_unavailable', 'この面談パックは購入できません。');
            }
            if ($pack->price !== $displayAmount || $pack->meeting_count !== $displayQuantity) {
                throw new PurchaseStartException('pack_changed', '面談パックの内容が変更されました。最新情報で選び直してください。');
            }

            $this->expectedLiveMode();
            $payment = $currentBuyer->payments()->create([
                'meeting_pack_id' => $pack->id,
                'pack_name' => $pack->name,
                'amount' => $pack->price,
                'quantity' => $pack->meeting_count,
                'currency' => 'jpy',
                'status' => PaymentStatus::Pending,
                'operation_id' => $operationId,
            ])->refresh();

            $payment->checkout_parameters = $this->parameters($payment);
            $payment->checkout_only_attempt_started_at = now();
            $payment->save();

            // 初回もDBから読み戻し、JSONのキー順序と期限の秒精度を再試行時とそろえる。
            return [$payment->refresh(), true];
        });

        if ($payment->status !== PaymentStatus::Pending) {
            return $this->terminalResult($payment);
        }

        $creatingSession = $payment->stripe_checkout_session_id === null;
        if ($creatingSession && ($payment->checkout_parameters === null
            || now()->timestamp >= $payment->created_at->copy()->addMinutes(config('stripe.checkout_retry_minutes'))->timestamp
            || ($payment->checkout_parameters['expires_at'] ?? 0) < now()->timestamp + 1800)) {
            $this->log($payment, 'create', 'retry_unavailable');

            throw new PurchaseStartException('review_required', '決済の結果を確認しています。再購入せず、運営にご確認ください。', $payment->operation_id);
        }

        $expectedLiveMode = $this->expectedLiveMode($payment->operation_id);
        try {
            $session = $creatingSession
                ? $this->checkout->create($payment->checkout_parameters, 'meeting-quota-checkout:'.$payment->id)
                : $this->checkout->retrieve($payment->stripe_checkout_session_id);
        } catch (StripeCheckoutException $exception) {
            if ($firstAttempt && $exception->creationRejectedBeforeExecution
                && $this->failOnlyAttempt($payment)) {
                $this->log($payment, 'create', 'creation_not_executed', requestId: $exception->requestId);

                throw new PurchaseStartException('creation_not_executed', '決済画面を作成できませんでした。購入一覧から新しい操作でお試しください。', $payment->operation_id);
            }

            $canRetry = in_array($exception->reason, ['result_unknown', 'request_in_progress'], true);
            $this->log($payment, $creatingSession ? 'create' : 'retrieve', $exception->reason, requestId: $exception->requestId);

            throw new PurchaseStartException(
                $exception->reason,
                '決済の結果を確認できませんでした。再購入せず、元の購入操作をご確認ください。',
                $payment->operation_id,
                $canRetry,
            );
        }

        if (($session->livemode ?? null) !== $expectedLiveMode) {
            $this->log($payment, 'session_response', 'session_mode_mismatch');

            throw new PurchaseStartException('session_mode_mismatch', '決済環境を確認できません。運営にお問い合わせください。', $payment->operation_id);
        }

        $sessionId = $session->id ?? null;
        if (! is_string($sessionId) || $sessionId === ''
            || (! $creatingSession && $sessionId !== $payment->stripe_checkout_session_id)) {
            $this->log($payment, 'session_response', 'session_mismatch');

            throw new PurchaseStartException('session_mismatch', '決済情報の確認が必要です。', $payment->operation_id);
        }

        try {
            $payment = $this->saveSession($payment, $session);
        } catch (QueryException $exception) {
            if ($exception instanceof UniqueConstraintViolationException
                && preg_match("/ for key '(?:payments\.)?payments_stripe_(?:session|intent)_unique'\z/", $exception->errorInfo[2] ?? '') === 1) {
                $this->log($payment, 'save_session', 'identifier_in_use', $sessionId);

                throw new PurchaseStartException('session_mismatch', '決済情報の確認が必要です。', $payment->operation_id);
            }

            $this->log($payment, 'save_session', $exception::class, $sessionId);

            throw new PurchaseStartException(
                'session_save_failed',
                '決済情報を保存できませんでした。再購入せず、元の購入操作から再開してください。',
                $payment->operation_id,
                true,
            );
        }
        if ($payment->status !== PaymentStatus::Pending) {
            return $this->terminalResult($payment);
        }
        if ($session->payment_status === 'paid') {
            return new PurchaseStartResult($payment, 'confirmation');
        }
        if ($session->status === 'open' && $session->payment_status === 'unpaid'
            && $session->expires_at > now()->timestamp && is_string($session->url)
            && parse_url($session->url, PHP_URL_SCHEME) === 'https'
            && parse_url($session->url, PHP_URL_HOST) === 'checkout.stripe.com') {
            return new PurchaseStartResult($payment, 'checkout', $session->url);
        }

        return new PurchaseStartResult($payment, 'unavailable');
    }

    private function failOnlyAttempt(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment): bool {
            User::withTrashed()->lockForUpdate()->findOrFail($payment->user_id);
            $current = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($current->status !== PaymentStatus::Pending || $current->stripe_checkout_session_id !== null
                || $current->stripe_payment_intent_id !== null || $current->checkout_only_attempt_started_at === null) {
                return false;
            }

            $current->status = PaymentStatus::Failed;

            return $current->save();
        });
    }

    private function expectedLiveMode(?string $operationId = null): bool
    {
        try {
            return StripeCheckoutClient::expectedLiveMode();
        } catch (StripeCheckoutException) {
            throw new PurchaseStartException('configuration', '決済環境の設定を確認できません。運営にお問い合わせください。', $operationId);
        }
    }

    private function parameters(Payment $payment): array
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['https', 'http'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new PurchaseStartException('configuration', '決済画面の設定を確認できません。');
        }

        return [
            'mode' => 'payment',
            'ui_mode' => 'hosted_page',
            'payment_method_types' => ['card'],
            'adaptive_pricing' => ['enabled' => false],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $payment->currency,
                    'unit_amount' => $payment->amount,
                    'product_data' => ['name' => $payment->pack_name],
                ],
            ]],
            'metadata' => ['payment_id' => $payment->id, 'user_id' => $payment->user_id],
            'client_reference_id' => $payment->id,
            'success_url' => $baseUrl.'/meeting-quota/success?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $baseUrl.'/meeting-quota/checkout',
            'expires_at' => $payment->created_at->copy()->addMinutes(config('stripe.checkout_session_minutes'))->timestamp,
        ];
    }

    private function saveSession(Payment $payment, Session $session): Payment
    {
        return DB::transaction(function () use ($payment, $session): Payment {
            User::withTrashed()->lockForUpdate()->findOrFail($payment->user_id);
            $current = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $intentId = $session->payment_intent ?? null;

            if (($current->stripe_checkout_session_id !== null && $current->stripe_checkout_session_id !== $session->id)
                || ($intentId !== null && $current->stripe_payment_intent_id !== null
                    && $current->stripe_payment_intent_id !== $intentId)) {
                $this->log($current, 'save_session', 'session_mismatch', $session->id);

                throw new PurchaseStartException('session_mismatch', '決済情報の確認が必要です。', $current->operation_id);
            }
            if ($current->status === PaymentStatus::Pending) {
                $current->stripe_checkout_session_id ??= $session->id;
                $current->stripe_payment_intent_id ??= $intentId;
                if ($current->isDirty()) {
                    $current->save();
                }
            }

            return $current;
        });
    }

    private function terminalResult(Payment $payment): PurchaseStartResult
    {
        return new PurchaseStartResult(
            $payment,
            $payment->status === PaymentStatus::Completed && $payment->stripe_checkout_session_id !== null
                ? 'confirmation'
                : 'unavailable',
        );
    }

    private function log(Payment $payment, string $stage, string $reason, ?string $sessionId = null, ?string $requestId = null): void
    {
        Log::warning('Meeting quota checkout requires attention.', [
            'payment_id' => $payment->id,
            'operation_id' => $payment->operation_id,
            'stripe_session_id' => $sessionId ?? $payment->stripe_checkout_session_id,
            'stripe_request_id' => $requestId,
            'stage' => $stage,
            'reason' => $reason,
        ]);
    }
}
