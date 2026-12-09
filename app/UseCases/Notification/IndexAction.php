<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use App\Services\NotificationVisibility;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class IndexAction
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function __invoke(User $user, string $tab, int $page, string $path): array
    {
        return DB::transaction(function () use ($user, $tab, $page, $path): array {
            $query = $this->visibility->visibleTo($user);
            $unreadCount = (clone $query)->whereNull('read_at')->count();
            $total = $tab === 'unread' ? $unreadCount : $query->count();
            $query->when($tab === 'unread', fn ($unread) => $unread->whereNull('read_at'));

            $rows = $page <= max(1, (int) ceil($total / 20))
                ? $query->orderByDesc('created_at')->orderByDesc('id')->forPage($page, 20)->get()
                : collect();
            $notifications = (new LengthAwarePaginator($rows, $total, 20, $page, ['path' => $path]))
                ->appends(['tab' => $tab]);

            return compact('notifications', 'unreadCount', 'tab');
        });
    }
}
