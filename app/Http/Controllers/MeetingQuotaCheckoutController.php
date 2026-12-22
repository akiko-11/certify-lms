<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Exceptions\MeetingQuota\PurchaseStartException;
use App\Http\Requests\MeetingQuota\CheckoutStoreRequest;
use App\Models\User;
use App\Services\MeetingPackSale;
use App\UseCases\MeetingQuota\StartPurchaseAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\View\View;

class MeetingQuotaCheckoutController extends Controller
{
    public function index(Request $request, MeetingPackSale $sale): View
    {
        $user = $request->user();
        $pending = $user->payments()->where('status', PaymentStatus::Pending)->latest()->get();
        $plans = $sale->available()->whereNotIn('id', $pending->pluck('meeting_pack_id'))->get();

        $sessionKey = 'meeting-quota.checkout.'.$user->id;
        $operations = $request->session()->get($sessionKey, []);
        $usedOperations = $user->payments()->whereIn('operation_id', array_values($operations))->pluck('operation_id')->flip();
        $nextOperations = [];
        $tokens = [];
        foreach ($plans as $pack) {
            $operation = $operations[$pack->id] ?? null;
            if ($operation === null || $usedOperations->has($operation)) {
                $operation = strtolower((string) Str::ulid());
            }
            $nextOperations[$pack->id] = $operation;
            $tokens[$pack->id] = $this->token($user, $pack->id, $pack->price, $pack->meeting_count, $operation);
        }
        $request->session()->put($sessionKey, $nextOperations);

        return view('meeting-quota.checkout-select', compact('plans', 'pending', 'tokens'));
    }

    public function store(CheckoutStoreRequest $request, StartPurchaseAction $start): RedirectResponse
    {
        $user = $request->user();
        $input = $request->validated();
        try {
            $result = $start($user, $input['meeting_pack_id'], $input['amount'], $input['quantity'], $input['operation_id']);
        } catch (PurchaseStartException $exception) {
            $payment = $user->payments()->where('operation_id', $input['operation_id'])->first();
            if ($payment !== null && $exception->reason !== 'operation_conflict') {
                return redirect()->route('meeting-quota.success', ['purchase' => $payment->id])
                    ->with('error', $exception->getMessage());
            }

            return redirect()->route('meeting-quota.checkout.select')->with('error', $exception->getMessage());
        }

        if ($result->destination === 'checkout') {
            return redirect()->away($result->checkoutUrl);
        }

        $redirect = redirect()->route('meeting-quota.success', ['purchase' => $result->payment->id]);
        if ($result->destination === 'unavailable') {
            return $redirect->with('error', '決済画面を再開できません。表示されている購入状態をご確認ください。');
        }

        return $redirect;
    }

    public function show(Request $request): View
    {
        $user = $request->user();
        $sessionId = $request->query('session_id');
        $purchaseId = $request->query('purchase');
        $lookup = $user->payments();
        if ($sessionId !== null) {
            abort_unless(is_string($sessionId) && preg_match('/\Acs_[A-Za-z0-9_]{1,252}\z/', $sessionId) === 1, 404);
            $payment = $lookup->where('stripe_checkout_session_id', $sessionId)->firstOrFail();
        } else {
            abort_unless(is_string($purchaseId) && Str::isUlid($purchaseId), 404);
            $payment = $lookup->findOrFail($purchaseId);
        }
        $this->authorize('view', $payment);

        $canResume = $payment->status === PaymentStatus::Pending && ($payment->stripe_checkout_session_id !== null
            || ($payment->checkout_parameters !== null && $payment->created_at->copy()->addMinutes(config('stripe.checkout_retry_minutes'))->isFuture()));

        return view('meeting-quota.success', [
            'payment' => $payment,
            'resumeToken' => $canResume ? $this->token($user, $payment->meeting_pack_id, $payment->amount, $payment->quantity, $payment->operation_id) : null,
        ]);
    }

    private function token(User $user, string $packId, int $amount, int $quantity, string $operationId): string
    {
        return Crypt::encryptString(json_encode([
            'user_id' => $user->id,
            'meeting_pack_id' => $packId,
            'amount' => $amount,
            'quantity' => $quantity,
            'operation_id' => $operationId,
        ], JSON_THROW_ON_ERROR));
    }
}
