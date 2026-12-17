<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NotificationDispatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use RuntimeException;
use Throwable;

final class ExpandChatNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public function __construct(public readonly string $dispatchId)
    {
        $this->onConnection('database')->onQueue('notifications');
        $this->tries = config('notification_delivery.tries');
        $this->timeout = config('notification_delivery.parent_timeout');
    }

    public function backoff(): array
    {
        return config('notification_delivery.backoff');
    }

    public function handle(): void
    {
        try {
            $this->process();
        } catch (Throwable $failure) {
            throw new RuntimeException(
                'Notification job ExpandChatNotificationJob failed for dispatch '.$this->dispatchId.' ('.$failure::class.').'
            );
        }
    }

    private function process(): void
    {
        $request = NotificationDispatch::query()->findOrFail($this->dispatchId);

        foreach ($request->context['recipient_ids'] as $recipientId) {
            if ($request->fanout_cursor !== null && strcmp($recipientId, $request->fanout_cursor) <= 0) {
                continue;
            }

            Bus::dispatch(new DeliverNotificationJob($request->id, $recipientId, $request->type));

            NotificationDispatch::query()->whereKey($request->id)
                ->where(fn ($query) => $query->whereNull('fanout_cursor')->orWhere('fanout_cursor', '<', $recipientId))
                ->update(['fanout_cursor' => $recipientId]);
        }
    }
}
