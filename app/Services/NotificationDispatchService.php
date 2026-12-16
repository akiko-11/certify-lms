<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\DispatchAnnouncementJob;
use App\Jobs\ExpandChatNotificationJob;
use App\Models\NotificationDispatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

final class NotificationDispatchService
{
    public function record(NotificationType $type, string $sourceId, ?string $recipientId = null, array $context = []): NotificationDispatch
    {
        $key = implode(':', [$type->value, $sourceId, $recipientId, $context['scheduled_at'] ?? null]);

        return NotificationDispatch::query()->firstOrCreate(['event_key' => $key], [
            'type' => $type,
            'source_id' => $sourceId,
            'recipient_id' => $recipientId,
            'context' => $context,
        ]);
    }

    public function afterCommit(NotificationType $type, string $sourceId, ?string $recipientId = null, array $context = []): void
    {
        $id = $this->record($type, $sourceId, $recipientId, $context)->id;
        DB::afterCommit(fn () => $this->enqueue($id));
    }

    public function enqueue(string $id, bool $resumeChat = false): bool
    {
        try {
            $request = NotificationDispatch::query()->findOrFail($id);
            if ($request->enqueued_at !== null
                && ! ($resumeChat && NotificationDispatch::query()->whereKey($id)->incompleteChatExpansion()->exists())) {
                return true;
            }

            $job = match ($request->type) {
                NotificationType::AdminAnnouncement => new DispatchAnnouncementJob($id),
                NotificationType::ChatMessage => new ExpandChatNotificationJob($id),
                default => new DeliverNotificationJob($id, $request->recipient_id, $request->type),
            };

            Bus::dispatch($job);
            NotificationDispatch::query()->whereKey($id)->whereNull('enqueued_at')->update(['enqueued_at' => now()]);

            return true;
        } catch (Throwable $failure) {
            NotificationFailureLog::warning('Notification dispatch remains pending', $failure, ['dispatch_id' => $id]);

            return false;
        }
    }
}
