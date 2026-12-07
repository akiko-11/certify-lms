<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Enums\UserStatus;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class UpdateAction
{
    public function __invoke(EnrollmentNote $note, User $actor, string $body): void
    {
        DB::transaction(function () use ($note, $actor, $body): void {
            $current = $note->lockForMutation();
            $assigned = $current->enrollment->hasLockedCoachAssignment($actor);
            $currentActor = User::query()->sharedLock()->find($actor->getKey());
            abort_unless(
                $currentActor !== null && in_array($currentActor->status, [UserStatus::InProgress, UserStatus::Graduated], true),
                403,
            );
            Gate::forUser($currentActor)->authorize('update', [$current, $assigned]);

            if ($current->body !== $body) {
                $current->update(['body' => $body]);
            }
        });
    }
}
