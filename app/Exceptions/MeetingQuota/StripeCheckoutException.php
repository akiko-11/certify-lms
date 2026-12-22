<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingQuota;

use RuntimeException;

final class StripeCheckoutException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $requestId = null,
        public readonly bool $creationRejectedBeforeExecution = false,
    ) {
        parent::__construct('Stripe Checkout Session could not be confirmed.');
    }
}
