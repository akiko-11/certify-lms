<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Models\Payment;

final class PurchaseStartResult
{
    public function __construct(
        public readonly Payment $payment,
        public readonly string $destination,
        public readonly ?string $checkoutUrl = null,
    ) {}
}
