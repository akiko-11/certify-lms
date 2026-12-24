<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\StripeWebhookResult;
use App\Services\StripeWebhookVerifier;
use App\UseCases\MeetingQuota\HandleStripeWebhookAction;
use PHPUnit\Framework\Attributes\Group;
use Stripe\Event;
use Tests\TestCase;

#[Group('external-api')]
#[Group('stripe')]
class StripeWebhookVerifierTest extends TestCase
{
    private const SECRET = 'whsec_fixture_only';

    public function test_sdk_verifies_the_original_request_bytes(): void
    {
        config(['stripe.webhook_secret' => self::SECRET]);
        $body = '{"object": "event", "id":"evt_signed","type":"payment_intent.payment_failed","created":'.time().',"livemode":false,"data":{"object":{"object":"payment_intent","id":"pi_fixture"}}}';
        $signature = $this->signature($body, time());
        $verify = app(StripeWebhookVerifier::class);

        $this->assertInstanceOf(Event::class, $verify->verify($body, $signature));
        $this->assertSame(StripeWebhookResult::InvalidSignature, $verify->verify(str_replace(': ', ':', $body), $signature));
        $this->assertSame(StripeWebhookResult::Ignored, app(HandleStripeWebhookAction::class)($body, $signature));
    }

    public function test_rejects_missing_or_invalid_signature_expiry_malformed_payload_and_missing_secret(): void
    {
        config(['stripe.webhook_secret' => self::SECRET]);
        $body = '{"object":"event","id":"evt_signed","type":"checkout.session.completed","created":'.time().',"livemode":false,"data":{"object":{"object":"payment_intent","id":"pi_fixture"}}}';
        $verify = app(StripeWebhookVerifier::class);
        $this->assertSame(StripeWebhookResult::InvalidSignature, $verify->verify($body, null));
        $this->assertSame(StripeWebhookResult::InvalidSignature, $verify->verify($body, 't,v1=invalid'));
        $this->assertSame(StripeWebhookResult::InvalidSignature, $verify->verify($body, $this->signature($body, time() - 301)));
        foreach (['{broken', 'true', '[]', '{"object":"event"}'] as $invalid) {
            $this->assertSame(StripeWebhookResult::InvalidPayload, $verify->verify($invalid, $this->signature($invalid, time())));
        }
        config(['stripe.webhook_secret' => null]);
        $this->assertSame(StripeWebhookResult::RetryableFailure, $verify->verify($body, $this->signature($body, time())));
    }

    private function signature(string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);
    }
}
