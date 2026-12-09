<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Throwable;

final class NotificationFailureLog
{
    public static function warning(string $message, Throwable $failure, array $context): void
    {
        try {
            Log::warning($message, $context + ['exception' => $failure::class]);
        } catch (Throwable) {
            // A logging outage must not propagate or cause another attempt to write to the same logger.
        }
    }
}
