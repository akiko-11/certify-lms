<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use Carbon\Carbon;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * 担当コーチ集合の面談可能時間枠を 60 分単位で展開し、空きスロットを集計する Service。
 *
 * 受講生の予約画面が「該当資格の担当コーチ全員の有効枠 Union」を 1 日単位で取得し、
 * LMSとGoogleカレンダーの予約済時刻を除外して各スロットの「予約可能なコーチ数」を返す。受講生にコーチ個別は提示せず、
 * 予約確定時にコーチを自動割当する。
 */
final class MeetingAvailabilityService
{
    public function __construct(private readonly GoogleCalendarService $googleCalendar) {}

    /**
     * 指定 Certification の担当コーチ集合について、指定日 1 日分の 60 分単位空きスロットを返す。
     *
     * @return Collection<int, array{slot_start: Carbon, slot_end: Carbon, available_coach_count: int}>
     */
    public function slotsForCertification(Certification $certification, Carbon $date): Collection
    {
        $dayStart = $date->copy()->startOfDay();
        $coaches = $certification->coaches()->get();
        if ($coaches->isEmpty()) {
            return collect();
        }

        $availabilities = $this->availabilitiesForDay($coaches, $date);

        $existingMeetings = $this->occupiedMeetings($coaches, $dayStart, $dayStart->copy()->addDay())
            ->get(['coach_id', 'scheduled_at']);

        // 予約済スロットを (coach_id => Set<H:i>) で索引化
        $bookedByCoach = $existingMeetings
            ->groupBy('coach_id')
            ->map(fn ($rows) => $rows->map(fn (Meeting $m) => $m->scheduled_at->format('H:i'))->all());

        $busyByCoach = $this->googleBusyByCoach(
            $coaches->whereInStrict('id', $availabilities->pluck('coach_id')),
            $dayStart,
            $dayStart->copy()->addDay(),
        );
        $slotCoaches = [];

        foreach ($availabilities as $availability) {
            foreach ($this->slotStarts($availability, $date) as $slot) {
                $slotKey = $slot->format('H:i');
                $booked = $bookedByCoach[$availability->coach_id] ?? [];

                if (! in_array($slotKey, $booked, true)
                    && ! $this->overlapsGoogleBusy($slot, $busyByCoach[$availability->coach_id]['periods'])) {
                    $slotCoaches[$slotKey][$availability->coach_id] = true;
                }
            }
        }

        ksort($slotCoaches);

        return collect($slotCoaches)->map(function (array $coachIds, string $time) use ($date) {
            $start = Carbon::parse($date->format('Y-m-d').' '.$time, $date->getTimezone());

            return [
                'slot_start' => $start,
                'slot_end' => $start->copy()->addHour(),
                'available_coach_count' => count($coachIds),
            ];
        })->values();
    }

    /**
     * 希望時刻に有効な60分枠を持つ担当コーチを返す。予約による空き状況は別途判定する。
     *
     * @return Collection<int, User>
     *
     * @throws MeetingOutOfAvailabilityException
     */
    public function validateSlot(Certification $certification, Carbon $scheduledAt): Collection
    {
        $coaches = $certification->coaches()->get();
        $eligible = [];

        foreach ($this->availabilitiesForDay($coaches, $scheduledAt) as $availability) {
            foreach ($this->slotStarts($availability, $scheduledAt) as $slot) {
                if ($slot->equalTo($scheduledAt)) {
                    $eligible[$availability->coach_id] = true;
                    break;
                }
            }
        }

        if ($eligible === []) {
            throw new MeetingOutOfAvailabilityException;
        }

        return $coaches->filter(fn (User $coach) => isset($eligible[$coach->id]))->values();
    }

    /**
     * @param Collection<int, User> $coaches
     *
     * @return Collection<int, User>
     */
    public function availableCoaches(Collection $coaches, Carbon $scheduledAt): Collection
    {
        $minuteStart = $scheduledAt->copy()->startOfMinute();
        $bookedCoachIds = $this->occupiedMeetings($coaches, $minuteStart, $minuteStart->copy()->addMinute())
            ->pluck('coach_id');

        return $coaches->whereNotInStrict('id', $bookedCoachIds)->values();
    }

    /**
     * @param Collection<int, User> $coaches
     * @param array<string, array{account_id: string|null, periods: list<array{start: Carbon, end: Carbon}>}> $previous
     *
     * @return array<string, array{account_id: string|null, periods: list<array{start: Carbon, end: Carbon}>}>
     */
    public function googleBusyByCoach(Collection $coaches, Carbon $start, Carbon $end, array $previous = []): array
    {
        $accounts = $this->googleAccountIds($coaches);

        return $coaches->mapWithKeys(function (User $coach) use ($accounts, $previous, $start, $end): array {
            $accountId = $accounts[$coach->id] ?? null;
            $cached = $previous[$coach->id] ?? null;
            if ($cached !== null && $cached['account_id'] === $accountId) {
                return [$coach->id => $cached];
            }

            return [$coach->id => $accountId === null
                ? ['account_id' => null, 'periods' => []]
                : $this->googleCalendar->busyPeriods($coach, $accountId, $start, $end)];
        })->all();
    }

    /**
     * @param Collection<int, User> $coaches
     *
     * @return array<string, string>
     */
    public function googleAccountIds(Collection $coaches): array
    {
        if ($coaches->isEmpty()) {
            return [];
        }

        return GoogleCredential::query()
            ->whereIn('user_id', $coaches->pluck('id'))
            ->pluck('google_account_id', 'user_id')
            ->all();
    }

    /** @param list<array{start: Carbon, end: Carbon}> $busyPeriods */
    public function overlapsGoogleBusy(Carbon $start, array $busyPeriods): bool
    {
        $end = $start->copy()->addHour();
        foreach ($busyPeriods as $period) {
            if ($start->lt($period['end']) && $end->gt($period['start'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Collection<int, User> $coaches
     *
     * @return Builder<Meeting>
     */
    private function occupiedMeetings(Collection $coaches, Carbon $start, Carbon $end): Builder
    {
        return Meeting::query()
            ->whereIn('coach_id', $coaches->pluck('id'))
            ->whereIn('status', [MeetingStatus::Reserved->value, MeetingStatus::Completed->value])
            ->where('scheduled_at', '>=', $start)
            ->where('scheduled_at', '<', $end);
    }

    /**
     * @param Collection<int, User> $coaches
     *
     * @return Collection<int, CoachAvailability>
     */
    private function availabilitiesForDay(Collection $coaches, Carbon $date): Collection
    {
        return CoachAvailability::query()
            ->whereIn('coach_id', $coaches->pluck('id'))
            ->where('day_of_week', $date->dayOfWeek)
            ->where('is_active', true)
            ->get();
    }

    /** @return Generator<int, Carbon> */
    private function slotStarts(CoachAvailability $availability, Carbon $date): Generator
    {
        $day = $date->toDateString();
        $start = Carbon::parse($day.' '.$availability->start_time, $date->getTimezone());
        $end = Carbon::parse($day.' '.$availability->end_time, $date->getTimezone());
        $hour = $start->copy()->startOfHour();
        $start = $start->equalTo($hour) ? $hour : $hour->addHour();

        while (($next = $start->copy()->addHour()) <= $end) {
            yield $start;
            $start = $next;
        }
    }
}
