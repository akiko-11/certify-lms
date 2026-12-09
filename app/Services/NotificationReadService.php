<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Throwable;

final class NotificationReadService
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    /** @param list<string> $sourceIds */
    public function markDisplayed(User $user, NotificationType $type, array $sourceIds): void
    {
        if (! $this->visibility->canUseInbox($user)) {
            return;
        }

        try {
            $readAt = now();
            foreach (array_chunk($sourceIds, 500) as $chunk) {
                $this->visibility->visibleTo($user)
                    ->where('type', $type->value)
                    ->whereIn('source_id', $chunk)
                    ->whereNull('read_at')
                    ->update(['read_at' => $readAt]);
            }
        } catch (Throwable $failure) {
            $this->logFailure($user, $type->value, $failure);
        }
    }

    public function viewMeeting(User $user, Meeting $meeting): Meeting
    {
        if (! $this->visibility->canUseInbox($user)) {
            return $meeting;
        }

        try {
            // Select the displayed state and both candidate IDs in a single consistent read.
            $candidates = DatabaseNotification::query()->select('id')
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->id)
                ->whereNull('read_at')
                ->whereColumn('notifications.source_id', 'meetings.id');

            $snapshot = Meeting::query()->select('meetings.*')->addSelect([
                'reservation_notification_id' => (clone $candidates)
                    ->where('notifications.type', NotificationType::MeetingReserved->value),
                'cancellation_notification_id' => $candidates
                    ->where('notifications.type', NotificationType::MeetingCanceled->value)
                    ->where('meetings.status', MeetingStatus::Canceled->value),
            ])->find($meeting->id);

            if ($snapshot !== null) {
                $meeting = $snapshot;
                $ids = array_values(array_filter([
                    $snapshot->reservation_notification_id,
                    $snapshot->cancellation_notification_id,
                ]));

                if ($ids !== []) {
                    $this->visibility->visibleTo($user)->whereKey($ids)
                        ->whereNull('read_at')->update(['read_at' => now()]);
                }
            }
        } catch (Throwable $failure) {
            $this->logFailure($user, 'meeting', $failure);
        }

        return $meeting;
    }

    private function logFailure(User $user, string $source, Throwable $failure): void
    {
        NotificationFailureLog::warning('Could not mark business notifications as read', $failure, [
            'recipient_id' => $user->id,
            'source' => $source,
        ]);
    }
}
