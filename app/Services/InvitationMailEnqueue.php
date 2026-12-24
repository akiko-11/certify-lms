<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvitationMailDeliveryStatus;
use App\Jobs\SendInvitationMailJob;
use App\Models\InvitationMailDelivery;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

final class InvitationMailEnqueue
{
    public function afterCommit(string $invitationId): void
    {
        $delivery = new InvitationMailDelivery(['invitation_id' => $invitationId]);
        if (! $delivery->save()) {
            throw new RuntimeException('Could not save the invitation mail delivery request.');
        }

        DB::afterCommit(fn () => $this->enqueue($invitationId));
    }

    public function enqueue(string $invitationId): bool
    {
        try {
            return DB::transaction(function () use ($invitationId): bool {
                $delivery = InvitationMailDelivery::query()->lockForUpdate()->find($invitationId);

                if ($delivery === null) {
                    return false;
                }

                if ($delivery->enqueued_at !== null || $delivery->status !== InvitationMailDeliveryStatus::Pending) {
                    return true;
                }

                $queue = Queue::connection('database');
                $job = new SendInvitationMailJob($invitationId);

                if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection()
                    || $job->timeout >= (int) config('queue.connections.database.retry_after')) {
                    throw new RuntimeException('Invalid invitation queue configuration.');
                }

                $queue->push($job->beforeCommit(), queue: $job->queue);
                if (! $delivery->forceFill(['enqueued_at' => now()])->save()) {
                    throw new RuntimeException('Could not record the invitation mail queue insertion.');
                }

                return true;
            });
        } catch (Throwable) {
            Log::warning('Invitation mail remains pending.', ['invitation_id' => $invitationId, 'reason' => 'enqueue_failed']);

            return false;
        }
    }
}
