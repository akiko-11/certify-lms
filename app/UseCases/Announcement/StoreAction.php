<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\Services\AnnouncementRecipients;
use App\Services\NotificationFailureLog;
use App\Services\NotificationMailUrl;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class StoreAction
{
    public function __construct(private readonly AnnouncementRecipients $recipients) {}

    /** @return array{announcement: Announcement, created: bool, mailFailed: bool} */
    public function __invoke(User $actor, array $data): array
    {
        try {
            [$announcement, $notifications] = DB::transaction(fn () => $this->register($actor, $data));
        } catch (UniqueConstraintViolationException $failure) {
            if (! str_starts_with($failure->getSql(), 'insert into `announcements` ')
                || (int) ($failure->errorInfo[1] ?? 0) !== 1062
                || ! preg_match("/ for key '(?:announcements\.)?announcements_submission_token_unique'\z/", $failure->errorInfo[2] ?? '')) {
                throw $failure;
            }

            $announcement = Announcement::query()->where('submission_token', $data['submission_token'])
                ->where('created_by_user_id', $actor->getKey())->first();
            if ($announcement === null) {
                throw $failure;
            }

            return ['announcement' => $announcement, 'created' => false, 'mailFailed' => false];
        }

        $mailFailed = false;
        if ($notifications !== []) {
            try {
                // The HTTP entry point owns the outer transaction and gets the result synchronously.
                DB::afterCommit(function () use ($announcement, $notifications, &$mailFailed): void {
                    $mailFailed = $this->sendMail($announcement, $notifications);
                });
            } catch (Throwable $failure) {
                $mailFailed = true;
                NotificationFailureLog::warning('Announcement mail could not be started', $failure, [
                    'announcement_id' => $announcement->id,
                ]);
            }
        }

        return ['announcement' => $announcement, 'created' => true, 'mailFailed' => $mailFailed];
    }

    private function register(User $actor, array $data): array
    {
        $currentActor = User::query()->sharedLock()->find($actor->getKey());
        abort_unless(
            $currentActor?->role === UserRole::Admin
                && in_array($currentActor->status, [UserStatus::InProgress, UserStatus::Graduated], true),
            403,
        );

        $targetType = AnnouncementTargetType::from($data['target_type']);
        // Claim the token before checking mutable targets. A rollback releases the claim.
        $announcement = Announcement::create([
            'title' => $data['title'],
            'body' => $data['body'],
            'target_type' => $targetType,
            'created_by_user_id' => $currentActor->id,
            'created_by_name' => $currentActor->name,
            'dispatched_count' => 0,
            'dispatched_at' => now(),
            'submission_token' => $data['submission_token'],
        ]);

        $candidateIds = match ($targetType) {
            AnnouncementTargetType::AllStudents => $this->recipients->students()->pluck('id'),
            AnnouncementTargetType::Certification => $this->certificationCandidates($announcement, $data['target_certification_id']),
            AnnouncementTargetType::User => collect([$data['target_user_id']]),
        };
        $students = $this->recipients->lockStudents($candidateIds);

        if ($targetType === AnnouncementTargetType::User) {
            $student = $students->first();
            if ($student === null) {
                throw ValidationException::withMessages(['target_user_id' => '配信対象に指定できる受講生を選択してください。']);
            }
            $announcement->fill(['target_user_id' => $student->id, 'target_user_name' => $student->name]);
        }

        $notifications = [];
        $attributes = $announcement->notificationAttributes();
        foreach ($students as $student) {
            $notice = $student->notifications()->create($attributes + ['id' => (string) Str::uuid()]);
            $notifications[$student->id] = $notice->id;
        }

        $announcement->fill(['dispatched_count' => count($notifications), 'dispatched_at' => now()])->save();

        return [$announcement, $notifications];
    }

    private function certificationCandidates(Announcement $announcement, string $id): Collection
    {
        $certification = $this->recipients->certifications()->sharedLock()->find($id);
        if ($certification === null) {
            throw ValidationException::withMessages(['target_certification_id' => '配信対象に指定できる資格を選択してください。']);
        }

        $announcement->fill([
            'target_certification_id' => $certification->id,
            'target_certification_name' => $certification->name,
        ]);

        return $this->recipients->learningStudentIds($certification);
    }

    private function sendMail(Announcement $announcement, array $notifications): bool
    {
        $failed = false;
        $summary = $announcement->summary();
        foreach ($notifications as $studentId => $notificationId) {
            try {
                $student = User::query()->find($studentId);
                if ($student === null || $student->status === UserStatus::Withdrawn) {
                    throw new RuntimeException('The announcement recipient has withdrawn.');
                }

                Notification::sendNow($student, new BusinessNotificationMail(
                    $announcement->title,
                    $summary,
                    NotificationMailUrl::to('notifications.show', $notificationId),
                    null,
                ));
            } catch (Throwable $failure) {
                $failed = true;
                NotificationFailureLog::warning('Announcement mail was not sent', $failure, [
                    'announcement_id' => $announcement->id,
                    'recipient_id' => $studentId,
                ]);
            }
        }

        return $failed;
    }
}
