<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\CoachMeetingLoadService;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use App\Services\NotificationDispatchService;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class StoreAction
{
    public function __construct(
        private readonly MeetingAvailabilityService $availability,
        private readonly CoachMeetingLoadService $coachLoad,
        private readonly MeetingQuotaService $quota,
        private readonly ConsumeQuotaAction $consumeQuota,
        private readonly NotificationDispatchService $notifications,
    ) {}

    public function __invoke(Enrollment $enrollment, Carbon $scheduledAt, string $topic): Meeting
    {
        $student = $enrollment->user;
        $certification = $enrollment->certification;
        $maxAttempts = 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $insertConflict = null;
            try {
                return DB::transaction(function () use (
                    $enrollment, $student, $certification, $scheduledAt, $topic, $attempt, &$maxAttempts, &$insertConflict,
                ): Meeting {
                    [$available, $eligibleCount] = $this->candidates($student, $certification, $scheduledAt);
                    if ($attempt === 1) {
                        $maxAttempts = $eligibleCount + 1;
                    }
                    $coach = $this->coachLoad->leastLoadedCoach($available);

                    try {
                        $meeting = Meeting::create([
                            'enrollment_id' => $enrollment->id,
                            'coach_id' => $coach->id,
                            'student_id' => $student->id,
                            'scheduled_at' => $scheduledAt,
                            'status' => MeetingStatus::Reserved->value,
                            'topic' => $topic,
                            'meeting_url_snapshot' => $coach->meeting_url,
                        ]);
                    } catch (UniqueConstraintViolationException $exception) {
                        if ((int) ($exception->errorInfo[1] ?? 0) === 1062
                            && preg_match("/ for key '(?:meetings\\.)?meetings_active_slot_unique'\\z/", $exception->errorInfo[2] ?? '') === 1) {
                            $insertConflict = $exception;
                        }

                        throw $exception;
                    }

                    $this->ensureFutureSlot($scheduledAt);
                    try {
                        $transaction = ($this->consumeQuota)($student, $meeting->id);
                    } catch (InsufficientMeetingQuotaException $exception) {
                        $this->ensureFutureSlot($scheduledAt);

                        throw $exception;
                    }
                    $meeting->update(['meeting_quota_transaction_id' => $transaction->id]);
                    $this->ensureFutureSlot($scheduledAt);
                    $this->notifications->afterCommit(
                        NotificationType::MeetingReserved,
                        $meeting->id,
                        $coach->id,
                        ['actor_name' => $student->name ?? '利用者'],
                    );
                    $this->ensureFutureSlot($scheduledAt);

                    return $meeting;
                });
            } catch (UniqueConstraintViolationException $exception) {
                // 再試行するのは当該INSERTの失敗だけ。外側トランザクションが残る場合は新しい読み取りを開始できない。
                if ($exception !== $insertConflict || DB::transactionLevel() !== 0) {
                    throw $exception;
                }
            }
        }

        return DB::transaction(function () use ($student, $certification, $scheduledAt): never {
            $this->candidates($student, $certification, $scheduledAt);

            throw new ServiceUnavailableHttpException(null, '面談予約が混み合っています。時間をおいて再度お試しください。');
        });
    }

    /** @return array{Collection<int, User>, int} */
    private function candidates(User $student, Certification $certification, Carbon $scheduledAt): array
    {
        $this->ensureFutureSlot($scheduledAt);

        $remaining = $this->quota->remaining($student);
        $this->ensureFutureSlot($scheduledAt);
        if ($remaining < 1) {
            throw new InsufficientMeetingQuotaException;
        }

        $eligible = $this->availability->validateSlot($certification, $scheduledAt);
        $this->ensureFutureSlot($scheduledAt);
        $available = $this->availability->availableCoaches($eligible, $scheduledAt);
        $this->ensureFutureSlot($scheduledAt);
        if ($available->isEmpty()) {
            throw new MeetingNoAvailableCoachException;
        }

        return [$available, $eligible->count()];
    }

    private function ensureFutureSlot(Carbon $scheduledAt): void
    {
        if ($scheduledAt->lessThanOrEqualTo(now())) {
            throw new MeetingOutOfAvailabilityException;
        }
    }
}
