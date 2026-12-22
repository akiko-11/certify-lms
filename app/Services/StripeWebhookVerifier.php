<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StripeWebhookResult;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\StripeObject;
use Stripe\Webhook;
use Throwable;
use TypeError;

final class StripeWebhookVerifier
{
    public function verify(string $body, ?string $signature): Event|StripeWebhookResult
    {
        $secret = config('stripe.webhook_secret');
        if (! is_string($secret) || trim($secret) === '') {
            try {
                Log::warning('Stripe webhook secret is not configured.');
            } catch (Throwable) {
                // Missing configuration is retryable even when logging is unavailable.
            }

            return StripeWebhookResult::RetryableFailure;
        }

        if ($signature === null || $signature === '') {
            return StripeWebhookResult::InvalidSignature;
        }
        foreach (explode(',', $signature) as $item) {
            if (! str_contains($item, '=')) {
                return StripeWebhookResult::InvalidSignature;
            }
        }

        try {
            $event = Webhook::constructEvent($body, $signature, $secret);
        } catch (SignatureVerificationException) {
            return StripeWebhookResult::InvalidSignature;
        } catch (UnexpectedValueException|TypeError) {
            return StripeWebhookResult::InvalidPayload;
        }

        return ($event->object ?? null) === 'event'
            && is_string($event->id ?? null) && preg_match('/\Aevt_[a-zA-Z0-9_]+\z/', $event->id) === 1
            && is_string($event->type ?? null) && $event->type !== ''
            && is_int($event->created ?? null) && $event->created > 0
            && is_bool($event->livemode ?? null)
            && ($event->data->object ?? null) instanceof StripeObject
            ? $event
            : StripeWebhookResult::InvalidPayload;
    }
}
