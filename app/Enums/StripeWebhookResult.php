<?php

declare(strict_types=1);

namespace App\Enums;

enum StripeWebhookResult: string
{
    case Completed = 'completed';
    case Duplicate = 'duplicate';
    case Expired = 'expired';
    case Ignored = 'ignored';
    case InvalidSignature = 'invalid_signature';
    case InvalidPayload = 'invalid_payload';
    case Mismatch = 'mismatch';
    case PurchaseNotFound = 'purchase_not_found';
    case RetryableFailure = 'retryable_failure';
}
