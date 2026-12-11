<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage as TransportReceipt;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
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
                NotificationType::MeetingReminderEve, NotificationType::MeetingReminderOneHourBefore => throw new InvalidArgumentException('Reminders must use the meeting reminder dispatch.'),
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
                NotificationType::MeetingReminderEve, NotificationType::MeetingReminderOneHourBefore => throw new InvalidArgumentException('Reminders must use the meeting reminder dispatch.'),
            };

            $recipients->select('id')->eachById(fn (User $recipient) => $this->deliverTo($event, $recipient->id));
        } catch (Throwable $failure) {
            $this->logFailure($type, $sourceId, null, 'recipients', $failure);
        }
    }

    public function deliverMeetingReminder(NotificationEvent $event): void
    {
        if (! $event->type->isMeetingReminder() || ! $event->source instanceof Meeting) {
            throw new InvalidArgumentException('A meeting reminder event is required.');
        }

        $meeting = $event->source;
        foreach (array_unique([$meeting->student_id, $meeting->coach_id]) as $recipientId) {
            try {
                DB::transaction(function () use ($meeting, $event, $recipientId): void {
                    $recipient = $this->lockReminderRecipient($meeting, $recipientId);
                    if ($recipient !== null) {
                        $recipient->notifications()->create($event->attributes() + ['id' => (string) Str::uuid()]);
                    }
                });
            } catch (Throwable $failure) {
                if (! $this->isDeliveryDuplicate($failure, 'notifications', 'notifications_recipient_event_unique')) {
                    $this->logFailure($event->type, $meeting->id, $recipientId, 'database', $failure);
                }
            }

            $this->deliverReminderMail($meeting, $event, $recipientId);
        }
    }

    private function deliverReminderMail(Meeting $meeting, NotificationEvent $event, string $recipientId): void
    {
        try {
            $claim = DB::transaction(function () use ($meeting, $event, $recipientId): ?array {
                $recipient = $this->lockReminderRecipient($meeting, $recipientId);
                if ($recipient === null) {
                    return null;
                }

                $claim = $this->mailClaim($recipient, $event);
                DB::table('notification_mail_claims')->insert($claim);

                return $claim;
            });
        } catch (Throwable $failure) {
            if (! $this->isDeliveryDuplicate($failure, 'notification_mail_claims', 'PRIMARY')) {
                $this->logFailure($event->type, $meeting->id, $recipientId, 'mail_claim', $failure);
            }

            return;
        }

        if ($claim === null) {
            return;
        }

        try {
            $mail = $event->mail();
            $mail->id = (string) Str::uuid();
            $recipient = DB::transaction(fn () => $this->lockReminderRecipient($meeting, $recipientId));
            if ($recipient === null) {
                $this->releaseReminderMailClaim($event, $recipientId, $claim);

                return;
            }
            if (! $recipient->routeNotificationFor('mail', $mail)) {
                throw new RuntimeException('No mail destination is available.');
            }
        } catch (Throwable $failure) {
            $this->logFailure($event->type, $meeting->id, $recipientId, 'mail_prepare', $failure);
            $this->releaseReminderMailClaim($event, $recipientId, $claim);

            return;
        }

        $transport = null;
        try {
            // Isolate the transport marker to this reminder without changing the shared mailer or its listeners.
            $mailer = clone app(MailFactory::class)->mailer();
            $transport = new class($mailer->getSymfonyTransport()) implements TransportInterface
            {
                public bool $entered = false;

                public function __construct(private readonly TransportInterface $delegate) {}

                public function send(RawMessage $message, ?Envelope $envelope = null): ?TransportReceipt
                {
                    $this->entered = true;

                    return $this->delegate->send($message, $envelope);
                }

                public function __toString(): string
                {
                    return (string) $this->delegate;
                }
            };
            $mailer->setSymfonyTransport($transport);
            $factory = new class($mailer) implements MailFactory
            {
                public function __construct(private readonly Mailer $mailer) {}

                public function mailer($name = null): Mailer
                {
                    return $this->mailer;
                }
            };
            $channel = new MailChannel($factory, app(Markdown::class));
            if (! $channel->send($recipient, $mail) instanceof SentMessage) {
                throw new RuntimeException('The mail transport did not return a receipt.');
            }
        } catch (Throwable $failure) {
            // An exception or null after handing off the message does not prove that it was unsent.
            $enteredTransport = $transport?->entered ?? false;
            $this->logFailure($event->type, $meeting->id, $recipientId, $enteredTransport ? 'mail' : 'mail_prepare', $failure);
            if (! $enteredTransport) {
                $this->releaseReminderMailClaim($event, $recipientId, $claim);
            }
        }
    }

    private function lockReminderRecipient(Meeting $candidate, string $recipientId): ?User
    {
        // Block meeting changes without conflicting with the shared meeting reads in read-all.
        $meeting = Meeting::query()->sharedLock()->find($candidate->id);
        if ($meeting === null || $meeting->status !== MeetingStatus::Reserved
            || ! $meeting->scheduled_at->equalTo($candidate->scheduled_at)
            || $meeting->enrollment_id !== $candidate->enrollment_id) {
            return null;
        }

        $recipient = User::query()->lockForUpdate()->find($recipientId);
        if ($recipient === null || $recipient->status !== UserStatus::InProgress
            || ! in_array($recipient->role, [UserRole::Student, UserRole::Coach], true)
            || ! $recipient->can('view', $meeting)
            || $meeting->scheduled_at->lessThanOrEqualTo(now('Asia/Tokyo'))) {
            return null;
        }

        return $recipient;
    }

    private function releaseReminderMailClaim(NotificationEvent $event, string $recipientId, array $claim): void
    {
        try {
            // Only the successful inserter releases its claim. Claims are never expired or reassigned.
            DB::table('notification_mail_claims')->where($claim)->delete();
        } catch (Throwable $failure) {
            $this->logFailure($event->type, $event->source->id, $recipientId, 'mail_claim_release', $failure);
        }
    }

    private function isDeliveryDuplicate(Throwable $failure, string $table, string $index): bool
    {
        $keyPattern = "/ for key '(?:".preg_quote($table, '/').'\\.)?'.preg_quote($index, '/')."'\\z/";

        return $failure instanceof UniqueConstraintViolationException
            && str_starts_with($failure->getSql(), 'insert into `'.$table.'` ')
            && (int) ($failure->errorInfo[1] ?? 0) === 1062
            && preg_match($keyPattern, $failure->errorInfo[2] ?? '') === 1;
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
                DB::table('notification_mail_claims')->insert($this->mailClaim($recipient, $event));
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

    private function mailClaim(User $recipient, NotificationEvent $event): array
    {
        return [
            'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => $recipient->id,
            'type' => $event->type->value,
            'source_id' => $event->source->id,
            'created_at' => now(),
        ];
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
