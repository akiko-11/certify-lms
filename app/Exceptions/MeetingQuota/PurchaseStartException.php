<?php

declare(strict_types=1);

namespace App\Exceptions\MeetingQuota;

use RuntimeException;

final class PurchaseStartException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $operationId = null,
        public readonly bool $canRetry = false,
    ) {
        parent::__construct($message);
    }
}
