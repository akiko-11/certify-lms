<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

final class NotificationMailUrl
{
    public static function to(string $route, string $id): string
    {
        $baseUrl = config('app.url');
        $parts = is_string($baseUrl) && filter_var($baseUrl, FILTER_VALIDATE_URL) ? parse_url($baseUrl) : false;
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The configured application URL is invalid for notification mail.');
        }

        return rtrim($baseUrl, '/').route($route, $id, absolute: false);
    }
}
