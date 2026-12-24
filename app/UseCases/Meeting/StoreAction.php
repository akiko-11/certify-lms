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
use App\Services\GoogleCalendarService;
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
        private readonly GoogleCalendarService $googleCalendar,
    ) {}

    public function __invoke(Enrollment $enrollment, Carbon $scheduledAt, string $topic): Meeting
    {
        $student = $enrollment->user;
        $certification = $enrollment->certification;
        $maxAttempts = 1;
        $googleBusy = [];
        DB::transaction(fn () => $this->ensureCanReserve($student, $scheduledAt));

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $insertConflict = null;
            $googleBusy = $this->loadGoogleAvailability($certification, $scheduledAt, $googleBusy);
            try {
                return DB::transaction(function () use (
                    $enrollment, $student, $certification, $scheduledAt, $topic, $attempt, $googleBusy, &$maxAttempts, &$insertConflict,
                ): Meeting {
                    [$available, $eligibleCount] = $this->candidates($student, $certification, $scheduledAt, $googleBusy);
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

                    $accountId = $googleBusy[$coach->id]['account_id'];
                    if ($accountId !== null) {
                        DB::afterCommit(fn () => $this->googleCalendar->createMeetingEvent($meeting->id, $accountId));
                    }

                    return $meeting;
                });
            } catch (UniqueConstraintViolationException $exception) {
                // 再試行するのは当該INSERTの失敗だけ。外側トランザクションが残る場合は新しい読み取りを開始できない。
                if ($exception !== $insertConflict || DB::transactionLevel() !== 0) {
                    throw $exception;
                }
            }
        }

        $googleBusy = $this->loadGoogleAvailability($certification, $scheduledAt, $googleBusy);

        return DB::transaction(function () use ($student, $certification, $scheduledAt, $googleBusy): never {
            $this->candidates($student, $certification, $scheduledAt, $googleBusy);

            throw new ServiceUnavailableHttpException(null, '面談予約が混み合っています。時間をおいて再度お試しください。');
        });
    }

    /**
     * @param array<string, array{account_id: string|null, periods: list<array{start: Carbon, end: Carbon}>}> $previous
     *
     * @return array<string, array{account_id: string|null, periods: list<array{start: Carbon, end: Carbon}>}>
     */
    private function loadGoogleAvailability(Certification $certification, Carbon $scheduledAt, array $previous): array
    {
        $this->ensureFutureSlot($scheduledAt);
        $eligible = $this->availability->validateSlot($certification, $scheduledAt);
        $end = $scheduledAt->copy()->addHour();
        $busy = $this->availability->googleBusyByCoach($eligible, $scheduledAt, $end, $previous);

        // Recheck links once after the network calls. Reuse results whose account did not change.
        return $this->availability->googleBusyByCoach($eligible, $scheduledAt, $end, $busy);
    }

    /**
     * @param array<string, array{account_id: string|null, periods: list<array{start: Carbon, end: Carbon}>}> $googleBusy
     *
     * @return array{Collection<int, User>, int}
     */
    private function candidates(User $student, Certification $certification, Carbon $scheduledAt, array $googleBusy): array
    {
        $this->ensureCanReserve($student, $scheduledAt);

        $eligible = $this->availability->validateSlot($certification, $scheduledAt);
        $this->ensureFutureSlot($scheduledAt);
        $available = $this->availability->availableCoaches($eligible, $scheduledAt);
        $accounts = $this->availability->googleAccountIds($available);
        $available = $available
            ->filter(fn (User $coach) => isset($googleBusy[$coach->id])
                && $googleBusy[$coach->id]['account_id'] === ($accounts[$coach->id] ?? null)
                && ! $this->availability->overlapsGoogleBusy($scheduledAt, $googleBusy[$coach->id]['periods']))
            ->values();
        $this->ensureFutureSlot($scheduledAt);
        if ($available->isEmpty()) {
            throw new MeetingNoAvailableCoachException;
        }

        return [$available, $eligible->count()];
    }

    private function ensureCanReserve(User $student, Carbon $scheduledAt): void
    {
        $this->ensureFutureSlot($scheduledAt);

        $lockedStudent = User::query()->lockForUpdate()->findOrFail($student->id);
        $remaining = $this->quota->remainingForUpdate($lockedStudent);
        $this->ensureFutureSlot($scheduledAt);
        if ($remaining < 1) {
            throw new InsufficientMeetingQuotaException;
        }
    }

    private function ensureFutureSlot(Carbon $scheduledAt): void
    {
        if ($scheduledAt->lessThanOrEqualTo(now())) {
            throw new MeetingOutOfAvailabilityException;
        }
    }
}
