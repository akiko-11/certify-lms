<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\NotificationDispatch;
use App\Services\NotificationDispatchService;
use Illuminate\Console\Command;

final class EnqueuePendingNotificationDispatchesCommand extends Command
{
    protected $signature = 'notifications:enqueue-pending {--id= : 配信依頼 ID} {--limit=100 : 最大件数}';

    protected $description = 'COMMIT 済みで未投入の通知配信依頼を DB キューへ投入する';

    public function handle(NotificationDispatchService $dispatch): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('--limit は1以上の整数を指定してください。');

            return self::INVALID;
        }

        $id = $this->option('id');
        $ids = NotificationDispatch::query()
            ->where(function ($query) use ($id): void {
                $query->whereNull('enqueued_at');
                if ($id !== null) {
                    $query->orWhere(fn ($chat) => $chat->incompleteChatExpansion());
                }
            })
            ->when($id, fn ($query) => $query->whereKey($id))
            ->orderBy('id')->limit($limit)->pluck('id');
        $failed = 0;
        foreach ($ids as $id) {
            if (! $dispatch->enqueue($id, resumeChat: $this->option('id') !== null)) {
                $failed++;
            }
        }

        $this->info('投入済み '.($ids->count() - $failed).' 件、未投入 '.$failed.' 件。');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
