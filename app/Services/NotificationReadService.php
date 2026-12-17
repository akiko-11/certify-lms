<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Models\User;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

final class NotificationReadService
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    /** @param list<string> $sourceIds */
    public function renderWithDisplayed(User $user, NotificationType $type, array $sourceIds, View $view): Response
    {
        if ($sourceIds === [] || ! $this->visibility->canUseInbox($user)) {
            return new Response($view);
        }

        return DB::transaction(function () use ($user, $type, $sourceIds, $view): Response {
            $this->markDisplayed($user, $type, $sourceIds);

            // Rendering uses the new badge count. A render error rolls back the read changes.
            return new Response($view);
        });
    }

    /** @param list<string> $sourceIds */
    public function markDisplayed(User $user, NotificationType $type, array $sourceIds): void
    {
        if (! $this->visibility->canUseInbox($user)) {
            return;
        }

        try {
            $readAt = now();
            DB::transaction(function () use ($user, $type, $sourceIds, $readAt): void {
                User::query()->lockForUpdate()->findOrFail($user->id);
                foreach (array_chunk(array_unique($sourceIds), 500) as $chunk) {
                    if (in_array($type, [NotificationType::ChatMessage, NotificationType::QaReply], true)) {
                        DB::table('notification_views')->upsert(array_map(fn ($id) => [
                            'user_id' => $user->id, 'type' => $type->value, 'source_id' => $id, 'read_at' => $readAt,
                        ], $chunk), ['user_id', 'type', 'source_id'], ['user_id']);
                    }

                    $this->visibility->visibleTo($user)
                        ->where('type', $type->value)
                        ->whereIn('source_id', $chunk)
                        ->whereNull('read_at')
                        ->update(['read_at' => $readAt]);
                }
            });
        } catch (Throwable $failure) {
            $this->logFailure($user, $type->value, $failure);
        }
    }

    /** @return array{Meeting, list<string>} */
    public function meetingSnapshot(User $user, Meeting $meeting): array
    {
        if (! $this->visibility->canUseInbox($user)) {
            return [$meeting, []];
        }

        try {
            // Select the displayed state and candidate IDs in a single consistent read.
            $candidates = DatabaseNotification::query()->select('id')
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->id)
                ->whereNull('read_at')
                ->whereColumn('notifications.source_id', 'meetings.id');

            $snapshot = Meeting::query()->select('meetings.*')->addSelect([
                'reservation_notification_id' => (clone $candidates)
                    ->where('notifications.type', NotificationType::MeetingReserved->value),
                'cancellation_notification_id' => (clone $candidates)
                    ->where('notifications.type', NotificationType::MeetingCanceled->value)
                    ->where('meetings.status', MeetingStatus::Canceled->value),
                'eve_reminder_notification_id' => (clone $candidates)
                    ->where('notifications.type', NotificationType::MeetingReminderEve->value),
                'hour_reminder_notification_id' => $candidates
                    ->where('notifications.type', NotificationType::MeetingReminderOneHourBefore->value),
            ])->find($meeting->id);

            if ($snapshot !== null) {
                return [$snapshot, array_values(array_filter([
                    $snapshot->reservation_notification_id,
                    $snapshot->cancellation_notification_id,
                    $snapshot->eve_reminder_notification_id,
                    $snapshot->hour_reminder_notification_id,
                ]))];
            }
        } catch (Throwable $failure) {
            $this->logFailure($user, 'meeting', $failure);
        }

        return [$meeting, []];
    }

    /**
     * @param list<string> $ids
     * @param Closure(): Response $renderWithCurrentBadge
     */
    public function readMeetingAfterRender(User $user, array $ids, Closure $renderWithCurrentBadge): ?Response
    {
        if ($ids === []) {
            return null;
        }

        $rendering = false;
        try {
            return DB::transaction(function () use ($user, $ids, $renderWithCurrentBadge, &$rendering): ?Response {
                $updated = $this->visibility->visibleTo($user)->whereKey($ids)
                    ->whereNull('read_at')->update(['read_at' => now()]);
                if ($updated === 0) {
                    return null;
                }

                // Roll back the read markers if rendering the updated badge fails.
                $rendering = true;

                return $renderWithCurrentBadge();
            });
        } catch (Throwable $failure) {
            if ($rendering) {
                throw $failure;
            }

            $this->logFailure($user, 'meeting', $failure);

            return null;
        }
    }

    private function logFailure(User $user, string $source, Throwable $failure): void
    {
        NotificationFailureLog::warning('Could not mark business notifications as read', $failure, [
            'recipient_id' => $user->id,
            'source' => $source,
        ]);
    }
}
