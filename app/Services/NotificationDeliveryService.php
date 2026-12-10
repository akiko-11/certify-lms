<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class NotificationDeliveryService
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function afterCommit(NotificationType $type, string $sourceId, string $actorId): void
    {
        DB::afterCommit(fn () => $this->deliver($type, $sourceId, $actorId));
    }

    public function deliver(NotificationType $type, string $sourceId, string $actorId): void
    {
        try {
            $source = match ($type) {
                NotificationType::ChatMessage => ChatMessage::query()->find($sourceId),
                NotificationType::MeetingReserved, NotificationType::MeetingCanceled => Meeting::query()->find($sourceId),
                NotificationType::QaReply => QaReply::query()->with('thread')->find($sourceId),
                NotificationType::AdminAnnouncement => throw new InvalidArgumentException('Announcements must use their own dispatch action.'),
            };

            if ($source === null) {
                return;
            }

            $actorName = User::withTrashed()->find($actorId)?->name ?? '利用者';
            $event = new NotificationEvent($type, $source, $actorName);
            $recipients = User::query()->whereKeyNot($actorId)->where('status', UserStatus::InProgress->value)
                ->whereIn('role', [UserRole::Student->value, UserRole::Coach->value]);

            match ($type) {
                NotificationType::ChatMessage => $recipients->whereIn('id', DB::table('chat_members')
                    ->select('user_id')->where('chat_room_id', $source->chat_room_id)),
                NotificationType::MeetingReserved => $recipients->whereKey($source->coach_id),
                NotificationType::MeetingCanceled => $recipients->whereKey([$source->student_id, $source->coach_id]),
                NotificationType::QaReply => $recipients->whereKey($source->thread->user_id),
                NotificationType::AdminAnnouncement => throw new InvalidArgumentException('Announcements must use their own dispatch action.'),
            };

            $recipients->select('id')->eachById(fn (User $recipient) => $this->deliverTo($event, $recipient->id));
        } catch (Throwable $failure) {
            $this->logFailure($type, $sourceId, null, 'recipients', $failure);
        }
    }

    private function deliverTo(NotificationEvent $event, string $recipientId): void
    {
        try {
            DB::transaction(function () use ($recipientId, $event): void {
                // Use the same recipient lock as read-all. Never hold it across SMTP.
                $recipient = User::query()->lockForUpdate()->find($recipientId);
                if ($this->eligible($recipient, $event)) {
                    $recipient->notifications()->create($event->attributes() + ['id' => (string) Str::uuid()]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // This recipient already has the in-app notification. The mail claim is independent.
        } catch (Throwable $failure) {
            $this->logFailure($event->type, $event->source->id, $recipientId, 'database', $failure);
        }

        try {
            $recipient = User::query()->find($recipientId);
            if (! $this->eligible($recipient, $event)) {
                return;
            }

            try {
                DB::table('notification_mail_claims')->insert([
                    'notifiable_type' => $recipient->getMorphClass(),
                    'notifiable_id' => $recipient->id,
                    'type' => $event->type->value,
                    'source_id' => $event->source->id,
                    'created_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return;
            }
        } catch (Throwable $failure) {
            $this->logFailure($event->type, $event->source->id, $recipientId, 'mail_claim', $failure);

            return;
        }

        try {
            $recipient = User::query()->find($recipientId);
            if ($this->eligible($recipient, $event)) {
                Notification::sendNow($recipient, $event->mail());
            }
        } catch (Throwable $failure) {
            $this->logFailure($event->type, $event->source->id, $recipientId, 'mail', $failure);
        }
    }

    private function eligible(?User $recipient, NotificationEvent $event): bool
    {
        return $recipient !== null && $recipient->status === UserStatus::InProgress
            && $this->visibility->canViewSource($recipient, $event->type, $event->source->id);
    }

    private function logFailure(NotificationType $type, string $sourceId, ?string $recipientId, string $stage, Throwable $failure): void
    {
        NotificationFailureLog::warning('Business notification failed', $failure, [
            'type' => $type->value,
            'source_id' => $sourceId,
            'recipient_id' => $recipientId,
            'stage' => $stage,
        ]);
    }
}
