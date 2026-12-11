<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CertificationStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

final class NotificationVisibility
{
    public function canUseInbox(User $user): bool
    {
        return in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && in_array($user->status, [UserStatus::InProgress, UserStatus::Graduated], true);
    }

    /** @return Builder<DatabaseNotification> */
    public function visibleTo(User $user): Builder
    {
        $query = DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id);

        if (! $this->canUseInbox($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($user): void {
            foreach (NotificationType::cases() as $type) {
                $visible->orWhere(function (Builder $branch) use ($user, $type): void {
                    $source = $this->sourceQuery($user, $type)
                        ->whereColumn('source.id', 'notifications.source_id');

                    match ($type) {
                        NotificationType::ChatMessage => $source->whereColumn('source.chat_room_id', 'notifications.chat_room_id'),
                        NotificationType::QaReply => $source->whereColumn('source.qa_thread_id', 'notifications.qa_thread_id')
                            ->whereColumn('source.id', 'notifications.qa_reply_id'),
                        default => null,
                    };

                    $branch->where('notifications.type', $type->value)->whereExists($source);
                });
            }
        });
    }

    public function canViewSource(User $user, NotificationType $type, string $sourceId): bool
    {
        return $this->canUseInbox($user)
            && $this->sourceQuery($user, $type)->where('source.id', $sourceId)->exists();
    }

    /**
     * Match the detail routes: chat and QA use active-learning, while meeting details are auth-only.
     * ChatRoomPolicy uses membership, MeetingPolicy uses the participant ID, and QaThreadPolicy uses
     * publication and current certification assignment.
     */
    private function sourceQuery(User $user, NotificationType $type): Query
    {
        $query = match ($type) {
            NotificationType::ChatMessage => DB::table('chat_messages as source')
                ->whereExists(fn (Query $members) => $members->from('chat_members')
                    ->whereColumn('chat_members.chat_room_id', 'source.chat_room_id')
                    ->where('chat_members.user_id', $user->id)),
            NotificationType::MeetingReserved, NotificationType::MeetingCanceled,
            NotificationType::MeetingReminderEve, NotificationType::MeetingReminderOneHourBefore => DB::table('meetings as source')
                ->where($user->role === UserRole::Coach ? 'source.coach_id' : 'source.student_id', $user->id),
            NotificationType::QaReply => DB::table('qa_replies as source')
                ->join('qa_threads', 'qa_threads.id', '=', 'source.qa_thread_id')
                ->join('certifications', 'certifications.id', '=', 'qa_threads.certification_id')
                ->where('certifications.status', CertificationStatus::Published->value)
                ->when($user->role === UserRole::Coach, fn (Query $qa) => $qa->whereExists(
                    fn (Query $assignments) => $assignments->from('certification_coach_assignments')
                        ->whereColumn('certification_coach_assignments.certification_id', 'qa_threads.certification_id')
                        ->where('certification_coach_assignments.user_id', $user->id)
                        ->whereNull('certification_coach_assignments.unassigned_at')
                )),
            NotificationType::AdminAnnouncement => DB::table('announcements as source')
                ->when($user->role !== UserRole::Student, fn (Query $announcements) => $announcements->whereRaw('1 = 0')),
        };

        if ($user->role === UserRole::Student && $user->status !== UserStatus::InProgress
            && in_array($type, [NotificationType::ChatMessage, NotificationType::QaReply], true)) {
            $query->whereRaw('1 = 0');
        }

        return $query->selectRaw('1');
    }
}
