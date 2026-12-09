<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

trait CreatesBusinessNotifications
{
    protected function notice(User $recipient, string $type, string $sourceId, array $attributes = []): DatabaseNotification
    {
        return $recipient->notifications()->create($attributes + [
            'id' => (string) Str::uuid(),
            'type' => $type,
            'source_id' => $sourceId,
            'data' => ['title' => '確認用通知', 'message' => '通知概要', 'notification_type' => $type],
        ]);
    }
}
