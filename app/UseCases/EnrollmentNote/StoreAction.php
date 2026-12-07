<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentNote;

use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class StoreAction
{
    public function __invoke(Enrollment $enrollment, User $actor, string $body): void
    {
        DB::transaction(function () use ($enrollment, $actor, $body): void {
            $current = Enrollment::query()->lockForUpdate()->findOrFail($enrollment->getKey());
            // 担当割当をIDで確認してから、退会処理と同期するため操作ユーザーを共有ロックする。
            $assigned = $current->hasLockedCoachAssignment($actor);
            $currentActor = User::query()->sharedLock()->find($actor->getKey());
            abort_unless(
                $currentActor !== null && in_array($currentActor->status, [UserStatus::InProgress, UserStatus::Graduated], true),
                403,
            );
            Gate::forUser($currentActor)->authorize('create', [EnrollmentNote::class, $current, $assigned]);

            $note = $current->notes()->make(['body' => $body]);
            $note->author()->associate($currentActor);
            $note->save();
        });
    }
}
