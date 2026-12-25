<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\Services\AnnouncementRecipients;
use App\Services\NotificationDispatchService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StoreAction
{
    public function __construct(
        private readonly AnnouncementRecipients $recipients,
        private readonly NotificationDispatchService $dispatches,
    ) {}

    /** @return array{announcement: Announcement, created: bool} */
    public function __invoke(User $actor, array $data): array
    {
        try {
            return DB::transaction(fn () => $this->register($actor, $data));
        } catch (UniqueConstraintViolationException $failure) {
            if (! str_starts_with($failure->getSql(), 'insert into `announcements` ')
                || (int) ($failure->errorInfo[1] ?? 0) !== 1062
                || ! preg_match("/ for key '(?:announcements\\.)?announcements_submission_token_unique'\\z/", $failure->errorInfo[2] ?? '')) {
                throw $failure;
            }

            $announcement = Announcement::query()->where('submission_token', $data['submission_token'])
                ->where('created_by_user_id', $actor->getKey())->first();
            if ($announcement === null) {
                throw $failure;
            }

            return ['announcement' => $announcement, 'created' => false];
        }

    }

    /** @return array{announcement: Announcement, created: bool} */
    private function register(User $actor, array $data): array
    {
        $currentActor = User::query()->sharedLock()->find($actor->getKey());
        abort_unless(
            $currentActor?->role === UserRole::Admin
                && in_array($currentActor->status, [UserStatus::InProgress, UserStatus::Graduated], true),
            403,
        );

        $replay = Announcement::query()->where('submission_token', $data['submission_token'])
            ->where('created_by_user_id', $currentActor->id)->first();
        if ($replay !== null) {
            return ['announcement' => $replay, 'created' => false];
        }

        $targetType = AnnouncementTargetType::from($data['target_type']);
        // A concurrent repost must resolve to the existing announcement before checking its targets again.
        $announcement = Announcement::create([
            'title' => $data['title'],
            'body' => $data['body'],
            'target_type' => $targetType,
            'created_by_user_id' => $currentActor->id,
            'created_by_name' => $currentActor->name,
            'dispatched_count' => 0,
            'submission_token' => $data['submission_token'],
        ]);

        if ($targetType === AnnouncementTargetType::Certification) {
            $qualification = $this->recipients->certifications()->sharedLock()->find($data['target_certification_id']);
            if ($qualification === null) {
                throw ValidationException::withMessages(['target_certification_id' => '配信対象に指定できる資格を選択してください。']);
            }

            $announcement->update([
                'target_certification_id' => $qualification->id,
                'target_certification_name' => $qualification->name,
            ]);
        }

        if ($targetType === AnnouncementTargetType::User) {
            $student = $this->recipients->students()->sharedLock()->find($data['target_user_id']);
            if ($student === null) {
                throw ValidationException::withMessages(['target_user_id' => '配信対象に指定できる受講生を選択してください。']);
            }

            $announcement->update(['target_user_id' => $student->id, 'target_user_name' => $student->name]);
        }

        $this->dispatches->afterCommit(NotificationType::AdminAnnouncement, $announcement->id);

        return ['announcement' => $announcement, 'created' => true];
    }

    public function confirm(string $id): Announcement
    {
        return DB::transaction(function () use ($id): Announcement {
            $announcement = Announcement::query()->lockForUpdate()->findOrFail($id);
            if ($announcement->dispatched_at !== null) {
                return $announcement;
            }

            $students = $this->recipients->lockStudents($this->recipients->candidates($announcement));
            $attributes = $announcement->notificationAttributes();
            foreach ($students as $student) {
                $student->notifications()->create($attributes + ['id' => (string) Str::uuid()]);
            }

            $announcement->update([
                'created_by_name' => User::find($announcement->created_by_user_id)?->name ?? $announcement->created_by_name,
                'target_certification_name' => Certification::find($announcement->target_certification_id)?->name ?? $announcement->target_certification_name,
                'target_user_name' => User::find($announcement->target_user_id)?->name ?? $announcement->target_user_name,
                'dispatched_count' => $students->count(),
                'dispatched_at' => now(),
                'dispatch_failed_at' => null,
            ]);

            return $announcement;
        });
    }
}
