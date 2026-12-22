<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\StripeWebhookResult;
use App\Services\StripeWebhookVerifier;
use Stripe\Event;

final class HandleStripeWebhookAction
{
    public function __construct(
        private readonly StripeWebhookVerifier $verifier,
        private readonly ConfirmPurchaseAction $confirm,
    ) {}

    public function __invoke(string $body, ?string $signature): StripeWebhookResult
    {
        $verified = $this->verifier->verify($body, $signature);

        return $verified instanceof Event ? ($this->confirm)($verified) : $verified;
    }
}
