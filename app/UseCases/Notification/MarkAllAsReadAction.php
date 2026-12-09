<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use App\Services\NotificationVisibility;
use Illuminate\Support\Facades\DB;

final class MarkAllAsReadAction
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function __invoke(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $recipient = User::query()->lockForUpdate()->find($user->id);
            if ($recipient !== null) {
                $this->visibility->visibleTo($recipient)->whereNull('read_at')->update(['read_at' => now()]);
            }
        });
    }
}
