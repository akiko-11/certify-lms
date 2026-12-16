<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\NotificationDispatch;
use App\Models\QaReply;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class NotificationDeliveryService
{
    public function __construct(
        private readonly NotificationVisibility $visibility,
        private readonly NotificationMailTransport $transport,
    ) {}

    /** Returns true when the mail must be reported as an unknown delivery. */
    public function deliver(
        NotificationDispatch $request,
        string $recipientId,
        string $owner,
        ?string $notificationId = null,
        ?Carbon $leaseExpiresAt = null,
    ): bool {
        $type = $request->type;
        $source = match ($type) {
            NotificationType::ChatMessage => ChatMessage::query()->find($request->source_id),
            NotificationType::QaReply => QaReply::query()->find($request->source_id),
            NotificationType::AdminAnnouncement => Announcement::query()->find($request->source_id),
            default => Meeting::query()->find($request->source_id),
        };
        $claim = $this->claim($request, $recipientId);
        if ($source === null) {
            return $this->existingMailIsUnknown($claim);
        }

        $announcement = $source instanceof Announcement;
        if ($announcement && ! DB::table('notifications')->where([
            'id' => $notificationId,
            'notifiable_type' => (new User)->getMorphClass(),
            'notifiable_id' => $recipientId,
            'type' => $type->value,
            'source_id' => $source->id,
        ])->exists()) {
            return $this->existingMailIsUnknown($claim);
        }

        $getRecipient = fn () => $this->eligibleRecipient($request, $recipientId, $source);
        $event = $announcement ? null : new NotificationEvent(
            $type,
            $source,
            $request->context['actor_name'] ?? '利用者',
            $request->context['certification_name'] ?? null,
        );

        $databaseFailure = null;
        if ($event !== null) {
            try {
                DB::transaction(function () use ($getRecipient, $event): void {
                    $recipient = $getRecipient();
                    if ($recipient !== null) {
                        $readAt = $this->displayedAt($recipient, $event);
                        $recipient->notifications()->create($event->attributes() + ['id' => (string) Str::uuid(), 'read_at' => $readAt]);
                    }
                });
            } catch (Throwable $failure) {
                if (! $this->duplicateNotification($failure)) {
                    $databaseFailure = $failure;
                    $this->logFailure($request, $recipientId, 'database', $failure);
                }
            }
        }

        $createMail = fn () => $event?->mail() ?? new BusinessNotificationMail(
            $source->title,
            $source->summary(),
            NotificationMailUrl::to('notifications.show', $notificationId),
            null,
        );
        $unknown = $this->deliverMail(
            $request,
            $recipientId,
            $owner,
            $leaseExpiresAt ?? now()->addSeconds(config('queue.connections.database.retry_after')),
            $claim,
            $getRecipient,
            $createMail,
        );
        if ($databaseFailure !== null) {
            throw $databaseFailure;
        }

        return $unknown;
    }

    private function displayedAt(User $recipient, NotificationEvent $event): ?string
    {
        if (! in_array($event->type, [NotificationType::ChatMessage, NotificationType::QaReply], true)) {
            return null;
        }

        return DB::table('notification_views')->where([
            'user_id' => $recipient->id, 'type' => $event->type->value, 'source_id' => $event->source->id,
        ])->lockForUpdate()->first()?->read_at;
    }

    private function expiredReminder(NotificationDispatch $request): bool
    {
        if (! $request->type->isMeetingReminder()) {
            return false;
        }

        $now = now('Asia/Tokyo');
        $scheduled = Carbon::parse($request->context['scheduled_at'], 'Asia/Tokyo');

        return $scheduled->lessThanOrEqualTo($now)
            || ($request->type === NotificationType::MeetingReminderEve && $scheduled->isSameDay($now));
    }

    private function eligibleRecipient(NotificationDispatch $request, string $recipientId, Announcement|ChatMessage|Meeting|QaReply $source): ?User
    {
        $type = $request->type;
        if ($type->isMeetingReminder()) {
            $meeting = Meeting::query()->sharedLock()->find($source->id);
            if ($meeting === null || $meeting->status !== MeetingStatus::Reserved
                || $meeting->scheduled_at->toDateTimeString() !== $request->context['scheduled_at']
                || $meeting->enrollment_id !== $request->context['enrollment_id']) {
                return null;
            }
        }

        $recipient = User::query()->lockForUpdate()->find($recipientId);
        if ($type === NotificationType::AdminAnnouncement) {
            return $recipient !== null && $recipient->status !== UserStatus::Withdrawn ? $recipient : null;
        }

        if ($this->expiredReminder($request)) {
            return null;
        }

        return $recipient?->status === UserStatus::InProgress
            && $this->visibility->canViewSource($recipient, $type, $source->id) ? $recipient : null;
    }

    private function deliverMail(
        NotificationDispatch $request,
        string $recipientId,
        string $owner,
        Carbon $leaseExpiresAt,
        Builder $claim,
        Closure $getRecipient,
        Closure $createMail,
    ): bool {
        $attempt = (string) Str::uuid();
        try {
            [$recipient, $unknown] = DB::transaction(function () use ($request, $recipientId, $claim, $getRecipient, $owner, $attempt, $leaseExpiresAt): array {
                // Match registration and read-all's recipient locks before touching the claim.
                $recipient = $getRecipient();
                if ($this->existingMailIsUnknown($claim)) {
                    return [null, true];
                }
                if ($recipient === null) {
                    return [null, false];
                }

                $current = (clone $claim)->lockForUpdate()->first();
                if ($current?->status === 'unknown') {
                    return [null, true];
                }
                if ($current !== null && $current->status !== 'retryable'
                    && ! ($current->status === 'preparing' && $this->expired($current->lease_expires_at))) {
                    if (Str::before($current->owner ?? '', ':') === Str::before($owner, ':') && in_array($current->status, ['preparing', 'sending'], true)) {
                        throw new RuntimeException('The previous attempt still owns the notification mail.');
                    }

                    return [null, false];
                }

                $attributes = [
                    'status' => 'preparing',
                    'owner' => $owner,
                    'attempt_token' => $attempt,
                    'lease_expires_at' => $leaseExpiresAt,
                    'state_changed_at' => now(),
                ];
                if ($current === null) {
                    DB::table('notification_mail_claims')->insert($this->claimKey($request, $recipientId) + $attributes + ['created_at' => now()]);
                } else {
                    (clone $claim)->update($attributes);
                }

                return [$recipient, false];
            });
        } catch (Throwable $failure) {
            $this->logFailure($request, $recipientId, 'mail_claim', $failure);

            throw $failure;
        }
        if ($recipient === null) {
            return $unknown;
        }

        $owned = (clone $claim)->where('attempt_token', $attempt);
        $markedSending = false;
        $entered = false;
        $skipped = false;
        try {
            $mail = $createMail();
            $mail->id = (string) Str::uuid();
            $sent = $this->transport->send($recipient, $mail, function () use ($request, $owned, $getRecipient, &$markedSending, &$entered, &$skipped): bool {
                $markedSending = DB::transaction(function () use ($owned, $getRecipient): bool {
                    if ($getRecipient() === null) {
                        (clone $owned)->where('status', 'preparing')->delete();

                        return false;
                    }

                    return (clone $owned)->where('status', 'preparing')->update([
                        'status' => 'sending', 'state_changed_at' => now(),
                    ]) === 1;
                });
                if ($markedSending && $this->expiredReminder($request)) {
                    (clone $owned)->where('status', 'sending')->delete();
                    $markedSending = false;
                }

                $entered = $markedSending;
                $skipped = ! $entered;

                return $entered;
            });
            if ($skipped) {
                return false;
            }
            if (! $sent) {
                throw new RuntimeException('The mail transport did not return a receipt.');
            }

            if (! $this->setMailState($owned, 'sending', 'sent')) {
                throw new RuntimeException('The mail receipt could not be recorded.');
            }

            return false;
        } catch (Throwable $failure) {
            $temporaryRejection = $failure instanceof NotificationSmtpTemporaryRejection;
            $unknown = $entered && ! $temporaryRejection;
            $this->logFailure($request, $recipientId, $temporaryRejection ? 'smtp_rejected' : ($entered ? 'mail' : 'mail_prepare'), $failure);
            try {
                $this->setMailState($owned, $markedSending ? 'sending' : 'preparing', $unknown ? 'unknown' : 'retryable');
            } catch (Throwable $stateFailure) {
                $this->logFailure($request, $recipientId, 'mail_claim_update', $stateFailure);

                throw $stateFailure;
            }
            if ($unknown) {
                return true;
            }

            throw new RuntimeException(match (true) {
                $temporaryRejection => 'Notification mail was temporarily rejected before acceptance.',
                $failure->getMessage() === 'Unsupported notification mail transport.' => 'Unsupported notification mail transport.',
                default => 'Notification mail failed before transport.',
            });
        }
    }

    public function closeAbandonedMail(NotificationDispatch $request, string $recipientId, string $owner, ?Throwable $failure): void
    {
        $claim = $this->claim($request, $recipientId)->where('owner', $owner);
        if ($failure instanceof TimeoutExceededException) {
            $this->setMailState($claim, 'sending', 'unknown');

            return;
        }

        $this->existingMailIsUnknown($this->claim($request, $recipientId));
    }

    private function existingMailIsUnknown(Builder $claim): bool
    {
        $current = (clone $claim)->first();
        if ($current?->status === 'sending' && $this->expired($current->lease_expires_at)) {
            // The old attempt can no longer prove what happened. Keep its claim permanently.
            return $this->setMailState((clone $claim)->where('attempt_token', $current->attempt_token), 'sending', 'unknown')
                || (clone $claim)->lockForUpdate()->value('status') === 'unknown';
        }

        return $current?->status === 'unknown';
    }

    private function expired(?string $time): bool
    {
        return $time !== null && Carbon::parse($time)->lessThanOrEqualTo(now());
    }

    private function setMailState(Builder $claim, string $from, string $to): bool
    {
        return (clone $claim)->where('status', $from)->update(['status' => $to, 'state_changed_at' => now()]) === 1;
    }

    private function claim(NotificationDispatch $request, string $recipientId): Builder
    {
        return DB::table('notification_mail_claims')->where($this->claimKey($request, $recipientId));
    }

    private function claimKey(NotificationDispatch $request, string $recipientId): array
    {
        return [
            'notifiable_type' => (new User)->getMorphClass(),
            'notifiable_id' => $recipientId,
            'type' => $request->type->value,
            'source_id' => $request->source_id,
        ];
    }

    private function duplicateNotification(Throwable $failure): bool
    {
        return $failure instanceof UniqueConstraintViolationException
            && str_starts_with($failure->getSql(), 'insert into `notifications` ')
            && (int) ($failure->errorInfo[1] ?? 0) === 1062
            && preg_match("/ for key '(?:notifications\\.)?notifications_recipient_event_unique'\\z/", $failure->errorInfo[2] ?? '') === 1;
    }

    private function logFailure(NotificationDispatch $request, string $recipientId, string $stage, Throwable $failure): void
    {
        NotificationFailureLog::warning('Business notification failed', $failure, [
            'type' => $request->type->value,
            'source_id' => $request->source_id,
            'recipient_id' => $recipientId,
            'stage' => $stage,
        ]);
    }
}
