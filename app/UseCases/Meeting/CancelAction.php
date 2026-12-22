<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\NotificationDispatchService;
use App\UseCases\MeetingQuota\RefundQuotaAction;
use Illuminate\Support\Facades\DB;

final class CancelAction
{
    public function __construct(
        private readonly RefundQuotaAction $refundAction,
        private readonly GoogleCalendarService $googleCalendar,
    ) {}

    public function __invoke(
        Meeting $meeting,
        User $actor,
    ): void {
        DB::transaction(function () use ($meeting, $actor) {
            $student = User::withTrashed()->lockForUpdate()->findOrFail($meeting->student_id);
            $locked = Meeting::query()->whereKey($meeting->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== MeetingStatus::Reserved) {
                throw MeetingStatusTransitionException::forCancel();
            }

            if ($locked->scheduled_at->lessThanOrEqualTo(now())) {
                throw new MeetingAlreadyStartedException;
            }

            $locked->update([
                'status' => MeetingStatus::Canceled->value,
                'canceled_by_user_id' => $actor->id,
                'canceled_at' => now(),
            ]);

            // 消費済みの面談回数を受講生に返却
            ($this->refundAction)($student, $locked->id);

            foreach (array_diff(array_unique([$locked->student_id, $locked->coach_id]), [$actor->id]) as $recipientId) {
                app(NotificationDispatchService::class)->afterCommit(
                    NotificationType::MeetingCanceled,
                    $locked->id,
                    $recipientId,
                    ['actor_name' => $actor->name ?? '利用者'],
                );
            }

            DB::afterCommit(fn () => $this->googleCalendar->deleteMeetingEvent($locked->id));
        });
    }
}
