<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MeetingAvailabilityService;
use Carbon\Carbon;
use Google\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\GoogleCalendarMockHandler;
use Tests\TestCase;

class MeetingAvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    private function attachCoach(Certification $certification, User $coach): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }

    public function test_returns_only_full_hours_within_an_active_availability(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $this->attachCoach($certification, $coach);

        $date = Carbon::parse('2026-06-01'); // Monday (dayOfWeek=1)
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('10:30:00', '13:30:00')->create();

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $date);

        $this->assertSame(['11:00', '12:00'], $slots->map(fn (array $slot) => $slot['slot_start']->format('H:i'))->all());
        $this->assertSame('2026-06-01T13:00:00+09:00', $slots->last()['slot_end']->toIso8601String());
        $this->assertSame(1, $slots->first()['available_coach_count']);
    }

    public function test_excludes_existing_reserved_meetings(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $this->attachCoach($certification, $coach);

        $date = Carbon::parse('2026-06-01');
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        // 10:00 にすでに予約あり
        Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => Carbon::parse('2026-06-01 10:00:00'),
        ]);

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $date);

        $times = $slots->map(fn (array $s) => $s['slot_start']->format('H:i'))->all();
        $this->assertEquals(['09:00', '11:00'], $times);
    }

    public function test_excludes_inactive_availability(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $this->attachCoach($certification, $coach);

        $date = Carbon::parse('2026-06-01');
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '11:00:00')->inactive()->create();

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $date);

        $this->assertCount(0, $slots);
    }

    public function test_counts_each_coach_once_per_slot_even_with_overlapping_hours(): void
    {
        $certification = Certification::factory()->published()->create();
        $coachA = User::factory()->coach()->create();
        $coachB = User::factory()->coach()->create();
        $this->attachCoach($certification, $coachA);
        $this->attachCoach($certification, $coachB);

        $date = Carbon::parse('2026-06-01');
        CoachAvailability::factory()->forCoach($coachA)->onDay(1)->timeRange('09:00:00', '10:00:00')->create();
        CoachAvailability::factory()->forCoach($coachA)->onDay(1)->timeRange('08:30:00', '10:00:00')->create();
        CoachAvailability::factory()->forCoach($coachB)->onDay(1)->timeRange('09:00:00', '10:00:00')->create();

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $date);

        $this->assertCount(1, $slots);
        $this->assertSame(2, $slots->first()['available_coach_count']);
    }

    public function test_validate_slot_throws_when_outside_availability(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $this->attachCoach($certification, $coach);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '10:00:00')->create();

        $this->expectException(MeetingOutOfAvailabilityException::class);

        // 月曜の枠は 09-10 のみ。15:00 は枠外
        app(MeetingAvailabilityService::class)->validateSlot($certification, Carbon::parse('2026-06-01 15:00:00'));
    }

    public function test_validate_slot_succeeds_when_in_availability(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $this->attachCoach($certification, $coach);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();

        // 例外が起きないことを確認
        app(MeetingAvailabilityService::class)->validateSlot($certification, Carbon::parse('2026-06-01 09:00:00'));
        $this->addToAssertionCount(1);
    }

    public function test_booking_candidates_match_each_coachs_60_minute_slot_grid(): void
    {
        $certification = Certification::factory()->published()->create();
        $eligible = User::factory()->coach()->create();
        $offset = User::factory()->coach()->create();
        $tooShort = User::factory()->coach()->create();
        $unassigned = User::factory()->coach()->create();
        foreach ([$eligible, $offset, $tooShort] as $coach) {
            $this->attachCoach($certification, $coach);
        }
        CoachAvailability::factory()->forCoach($eligible)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();
        CoachAvailability::factory()->forCoach($offset)->onDay(1)->timeRange('09:30:00', '12:30:00')->create();
        CoachAvailability::factory()->forCoach($tooShort)->onDay(1)->timeRange('09:00:00', '10:59:00')->create();
        CoachAvailability::factory()->forCoach($unassigned)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();

        $scheduledAt = Carbon::parse('2026-06-01 10:00:00');
        $service = app(MeetingAvailabilityService::class);
        $candidates = $service->validateSlot($certification, $scheduledAt);
        $this->assertEqualsCanonicalizing([$eligible->id, $offset->id], $candidates->modelKeys());
        $this->assertEqualsCanonicalizing([$eligible->id, $offset->id], $service->availableCoaches($candidates, $scheduledAt)->modelKeys());

        Meeting::factory()->completed()->forCoach($eligible)->create(['scheduled_at' => $scheduledAt]);
        $this->assertEqualsCanonicalizing([$eligible->id, $offset->id], $service->validateSlot($certification, $scheduledAt)->modelKeys());
        $this->assertSame([$offset->id], $service->availableCoaches($candidates, $scheduledAt)->modelKeys());

        $this->expectException(MeetingOutOfAvailabilityException::class);
        $service->validateSlot($certification, $scheduledAt->copy()->addMinutes(30));
    }

    public function test_bookings_outside_the_requested_minute_do_not_block_the_coach(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $this->attachCoach($certification, $coach);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();

        $slot = Carbon::parse('2026-06-01 10:00:00');
        $factory = Meeting::factory()->forCoach($coach);
        $factory->create(['scheduled_at' => $slot->copy()->subSecond()]);
        $factory->create(['scheduled_at' => $slot->copy()->addMinute()]);
        $factory->create(['scheduled_at' => $slot->copy()->addDay()->addSeconds(30)]);

        $service = app(MeetingAvailabilityService::class);
        $this->assertSame([$coach->id], $service->availableCoaches($service->validateSlot($certification, $slot), $slot)->modelKeys());
        $this->assertSame(1, $service->slotsForCertification($certification, $slot)
            ->firstWhere('slot_start', $slot)['available_coach_count']);
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_slots_exclude_both_google_busy_periods_and_lms_bookings(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $this->attachCoach($certification, $coach);
        CoachAvailability::factory()->forCoach($coach)->monday()->timeRange('09:00:00', '12:00:00')->create();
        $coach->googleCredential()->create([
            'google_account_id' => 'fixture-calendar',
            'access_token' => 'fixture-access',
            'refresh_token' => 'fixture-refresh',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
        $day = Carbon::parse('2026-06-01');
        Meeting::factory()->reserved()->forCoach($coach)->create(['scheduled_at' => $day->copy()->setTime(10, 0)]);
        $this->mock(GoogleCalendarService::class)->shouldReceive('busyPeriods')->once()->withArgs(
            fn (User $user, string $account, Carbon $start, Carbon $end): bool => $user->is($coach)
                && $account === 'fixture-calendar' && $start->equalTo($day) && $end->equalTo($day->copy()->addDay()),
        )->andReturn(['account_id' => 'fixture-calendar', 'periods' => [
            ['start' => $day->copy()->setTime(9, 0), 'end' => $day->copy()->setTime(10, 0)],
        ]]);

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $day);

        $this->assertSame(['11:00'], $slots->map(fn (array $slot) => $slot['slot_start']->format('H:i'))->all());
        $this->assertSame([1], $slots->pluck('available_coach_count')->all());
    }

    #[TestWith([200, ['09:00', '11:00', '12:00'], [2, 2, 2]])]
    #[TestWith([503, ['09:00', '10:00', '11:00', '12:00'], [2, 1, 2, 2]])]
    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_display_batches_free_busy_and_falls_back_to_lms_on_failure(
        int $status,
        array $expectedTimes,
        array $expectedCounts,
    ): void {
        $certification = Certification::factory()->published()->create();
        $linked = User::factory()->coach()->create();
        $unlinked = User::factory()->coach()->create();
        foreach ([$linked, $unlinked] as $coach) {
            $this->attachCoach($certification, $coach);
            CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '13:00:00')->create();
        }
        $linked->googleCredential()->create([
            'google_account_id' => 'test-account',
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
        $date = Carbon::parse('2026-06-01');
        Meeting::factory()->reserved()->forCoach($unlinked)->create(['scheduled_at' => $date->copy()->setTime(10, 0)]);
        $response = new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'calendars' => ['primary' => ['busy' => [
                ['start' => '2026-06-01T01:00:00Z', 'end' => '2026-06-01T02:00:00Z'],
            ]]],
        ], JSON_THROW_ON_ERROR));
        $history = [];
        $handler = HandlerStack::create(new GoogleCalendarMockHandler([$response]));
        $handler->push(Middleware::history($history));
        $client = new Client;
        $client->setHttpClient(new HttpClient(['handler' => $handler]));
        $this->app->instance(Client::class, $client);
        config(['services.google_calendar' => [
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirect_uri' => 'http://localhost/settings/google-calendar/callback',
        ]]);

        if ($status === 503) {
            Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Log transport unavailable.'));
        }

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $date);

        $this->assertSame($expectedTimes, $slots->map(fn (array $slot) => $slot['slot_start']->format('H:i'))->all());
        $this->assertSame($expectedCounts, $slots->pluck('available_coach_count')->all());
        $this->assertCount(1, $history);
        $request = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => 'primary']], $request['items']);
        $this->assertTrue(Carbon::parse($request['timeMin'])->equalTo($date));
        $this->assertTrue(Carbon::parse($request['timeMax'])->equalTo($date->copy()->addDay()));
    }
}
