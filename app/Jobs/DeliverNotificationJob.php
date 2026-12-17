<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\NotificationType;
use App\Models\NotificationDispatch;
use App\Services\NotificationDeliveryService;
use App\Services\NotificationFailureLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class DeliverNotificationJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries;

    public int $timeout;

    private string $owner;

    public function __construct(
        public readonly string $dispatchId,
        public readonly string $recipientId,
        NotificationType $type,
        public readonly ?string $notificationId = null,
    ) {
        $this->onConnection('database');
        $this->onQueue(match (true) {
            $type->isMeetingReminder() => 'meeting-reminders',
            $type === NotificationType::AdminAnnouncement => 'announcement-mail',
            default => 'notifications',
        });
        $this->tries = config('notification_delivery.tries');
        $this->timeout = config('notification_delivery.recipient_timeout');
        $this->owner = (string) Str::uuid();
    }

    public function backoff(): array
    {
        return config('notification_delivery.backoff');
    }

    public function handle(NotificationDeliveryService $delivery): void
    {
        try {
            $this->process($delivery);
        } catch (Throwable $failure) {
            $reason = match ($failure->getMessage()) {
                'Notification mail failed before transport.' => ' Notification mail failed before transport.',
                'Notification mail was temporarily rejected before acceptance.' => ' SMTP temporarily rejected the message.',
                'Unsupported notification mail transport.' => ' Unsupported notification mail transport.',
                'The previous attempt still owns the notification mail.' => ' The previous attempt still owns the notification mail.',
                default => '',
            };
            throw new RuntimeException(
                'Notification job DeliverNotificationJob failed for dispatch '.$this->dispatchId.' ('.$failure::class.').'.$reason
            );
        }
    }

    private function process(NotificationDeliveryService $delivery): void
    {
        $request = NotificationDispatch::query()->findOrFail($this->dispatchId);
        $reservedAt = $this->job instanceof DatabaseJob ? $this->job->getJobRecord()->reserved_at : now()->timestamp;
        $leaseExpiresAt = Carbon::createFromTimestamp($reservedAt, config('app.timezone'))
            ->addSeconds(config('queue.connections.database.retry_after'));

        if ($delivery->deliver($request, $this->recipientId, $this->executionOwner(), $this->notificationId, $leaseExpiresAt)) {
            $this->fail(new RuntimeException('Notification mail delivery is unknown for dispatch '.$this->dispatchId.'.'));
        }
    }

    public function failed(?Throwable $failure): void
    {
        try {
            $request = NotificationDispatch::query()->find($this->dispatchId);
            if ($request !== null) {
                app(NotificationDeliveryService::class)->closeAbandonedMail($request, $this->recipientId, $this->executionOwner(), $failure);
            }
        } catch (Throwable $stateFailure) {
            NotificationFailureLog::warning('Could not persist notification job failure state', $stateFailure, [
                'dispatch_id' => $this->dispatchId,
                'stage' => 'delivery_failure_state',
            ]);
        }
    }

    private function executionOwner(): string
    {
        // A timeout can close a claim only in the Worker process that started it.
        static $processToken = null;
        $processToken ??= (string) Str::uuid();

        return $this->owner.':'.$processToken;
    }
}
