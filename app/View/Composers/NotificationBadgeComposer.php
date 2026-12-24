<?php

declare(strict_types=1);

namespace App\View\Composers;

use App\Enums\UserRole;
use App\Services\NotificationFailureLog;
use App\Services\NotificationVisibility;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Throwable;

final class NotificationBadgeComposer
{
    public function compose(View $view): void
    {
        $user = auth()->user();
        $visibility = app(NotificationVisibility::class);
        $showLink = Route::has('notifications.index') && $user !== null && $visibility->canUseInbox($user);
        $view->with('showNotificationLink', $showLink);
        $view->with('showNotificationPopover', $showLink || $user?->role === UserRole::Admin);

        if (! $showLink) {
            $view->with('notificationBadge', 0);

            return;
        }

        $attributes = request()->attributes;
        if (! $attributes->has('visibleUnreadNotificationCount')) {
            try {
                $count = $visibility->visibleTo($user)->whereNull('read_at')->count();
            } catch (Throwable $failure) {
                $count = null;
                NotificationFailureLog::warning('Could not count unread notifications', $failure, [
                    'recipient_id' => $user->id,
                ]);
            }
            $attributes->set('visibleUnreadNotificationCount', $count);
        }

        $view->with('notificationBadge', $attributes->get('visibleUnreadNotificationCount'));
    }
}
