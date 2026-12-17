<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\NotificationDispatch;
use App\Models\User;
use App\Services\NotificationFailureLog;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class DispatchAnnouncementJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public function __construct(public readonly string $dispatchId)
    {
        $this->onConnection('database')->onQueue('announcement-fanout');
        $this->tries = config('notification_delivery.tries');
        $this->timeout = config('notification_delivery.parent_timeout');
    }

    public function backoff(): array
    {
        return config('notification_delivery.backoff');
    }

    public function handle(StoreAction $store): void
    {
        try {
            $this->process($store);
        } catch (Throwable $failure) {
            throw new RuntimeException(
                'Notification job DispatchAnnouncementJob failed for dispatch '.$this->dispatchId.' ('.$failure::class.').'
            );
        }
    }

    private function process(StoreAction $store): void
    {
        $request = NotificationDispatch::query()->findOrFail($this->dispatchId);
        $announcement = $store->confirm($request->source_id);
        if ($announcement->fanout_completed_at !== null) {
            return;
        }

        // These rows have no recipient FK. Read actions change only read_at and withdrawal retains the rows.
        $snapshot = DB::table('notifications')->where([
            'source_id' => $announcement->id,
            'type' => $request->type->value,
            'notifiable_type' => (new User)->getMorphClass(),
        ]);
        $size = config('notification_delivery.fanout_page_size');
        $page = (clone $snapshot)
            ->when($announcement->fanout_cursor, fn ($query, $cursor) => $query->where('notifiable_id', '>', $cursor))
            ->orderBy('notifiable_id')->limit($size + 1)->get(['id', 'notifiable_id']);

        foreach ($page->take($size) as $notice) {
            Bus::dispatch(new DeliverNotificationJob($request->id, $notice->notifiable_id, $request->type, $notice->id));

            Announcement::query()->whereKey($announcement->id)
                ->where(fn ($query) => $query->whereNull('fanout_cursor')->orWhere('fanout_cursor', '<', $notice->notifiable_id))
                ->update(['fanout_cursor' => $notice->notifiable_id]);
        }

        if ($page->count() > $size) {
            Bus::dispatch(new self($request->id));

            return;
        }

        if ($snapshot->count() !== $announcement->dispatched_count) {
            throw new RuntimeException('The announcement recipient snapshot is incomplete.');
        }

        Announcement::query()->whereKey($announcement->id)->whereNull('fanout_completed_at')->update([
            'fanout_completed_at' => now(),
            'dispatch_failed_at' => null,
        ]);
    }

    public function failed(): void
    {
        try {
            $request = NotificationDispatch::query()->find($this->dispatchId);
            if ($request !== null) {
                Announcement::query()->whereKey($request->source_id)->whereNull('fanout_completed_at')
                    ->update(['dispatch_failed_at' => now()]);
            }
        } catch (Throwable $stateFailure) {
            NotificationFailureLog::warning('Could not persist notification job failure state', $stateFailure, [
                'dispatch_id' => $this->dispatchId,
                'stage' => 'announcement_failure_state',
            ]);
        }
    }
}
