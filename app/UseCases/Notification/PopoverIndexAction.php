<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use App\Services\NotificationVisibility;

final class PopoverIndexAction
{
    private const LIMIT = 20;

    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function __invoke(User $user, string $tab): array
    {
        $visible = $this->visibility->visibleTo($user);
        $unread = (clone $visible)->whereNull('read_at');
        $unreadCount = $unread->count();
        $notifications = ($tab === 'unread' ? $unread : $visible)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        return compact('notifications', 'unreadCount');
    }
}
