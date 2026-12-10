<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\NotificationVisibility;
use Illuminate\Notifications\DatabaseNotification;

final class ShowAction
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function __invoke(User $user, DatabaseNotification $notification, bool $markRead): DatabaseNotification
    {
        $visible = $this->visibility->visibleTo($user)->whereKey($notification->id)
            ->where('type', NotificationType::AdminAnnouncement->value);

        $displayed = (clone $visible)->firstOrFail();
        if ($markRead && $displayed->read_at === null) {
            $visible->whereNull('read_at')->update(['read_at' => now()]);
        }

        return $displayed;
    }
}
