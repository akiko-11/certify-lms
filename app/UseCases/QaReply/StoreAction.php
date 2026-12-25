<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Enums\NotificationType;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Services\NotificationDispatchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class StoreAction
{
    /**
     * 回答を保存する。
     */
    public function __invoke(
        QaThread $thread,
        User $user,
        array $validated
    ): QaReply {
        return DB::transaction(function () use ($thread, $user, $validated): QaReply {
            $thread = QaThread::query()->lockForUpdate()->findOrFail($thread->id);
            Gate::forUser($user)->authorize('create', [QaReply::class, $thread]);

            $reply = new QaReply;
            $reply->qa_thread_id = $thread->id;
            $reply->user_id = $user->id;
            $reply->body = $validated['body'];
            $reply->save();

            if ($thread->user_id !== $user->id) {
                app(NotificationDispatchService::class)->afterCommit(
                    NotificationType::QaReply,
                    $reply->id,
                    $thread->user_id,
                    ['actor_name' => $user->name ?? '利用者'],
                );
            }

            return $reply;
        });
    }
}
