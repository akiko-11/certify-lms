<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

final class AnnouncementSubmissionToken
{
    public static function issue(User $actor): string
    {
        $uuid = (string) Str::uuid();

        return $uuid.':'.self::signature($actor, $uuid);
    }

    public static function uuid(User $actor, string $token): ?string
    {
        [$uuid, $signature] = array_pad(explode(':', $token, 2), 2, '');

        return Str::isUuid($uuid) && hash_equals(self::signature($actor, $uuid), $signature) ? $uuid : null;
    }

    private static function signature(User $actor, string $uuid): string
    {
        return hash_hmac('sha256', $uuid.':'.$actor->getKey(), config('app.key'));
    }
}
