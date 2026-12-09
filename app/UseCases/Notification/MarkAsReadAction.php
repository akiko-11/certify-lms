<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\NotificationVisibility;
use Illuminate\Notifications\DatabaseNotification;

final class MarkAsReadAction
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function __invoke(User $user, DatabaseNotification $notification): ?string
    {
        $visible = $this->visibility->visibleTo($user)->whereKey($notification->id);
        $updated = (clone $visible)->whereNull('read_at')->update(['read_at' => now()]);

        if ($updated === 0 && ! $visible->exists()) {
            return null;
        }

        $type = NotificationType::from($notification->type);

        return route($type->routeName(), $notification->{$type->targetColumn()});
    }
}
