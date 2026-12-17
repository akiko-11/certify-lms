<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\MeetingStatus;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\TestCase;

final class SendMeetingRemindersCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'notifications:send-meeting-reminders';

    public function test_eve_uses_the_full_next_jst_day_even_for_a_manual_run_across_year_end(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 21:20:30', 'Asia/Tokyo'));
        $today = Meeting::factory()->create(['scheduled_at' => '2026-12-31 23:59:59']);
        $first = Meeting::factory()->create(['scheduled_at' => '2027-01-01 00:00:00', 'created_at' => now()]);
        $last = Meeting::factory()->create(['scheduled_at' => '2027-01-01 23:59:59']);
        $later = Meeting::factory()->create(['scheduled_at' => '2027-01-02 00:00:00']);

        $this->artisan(self::COMMAND, ['--window' => 'eve'])->assertSuccessful();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));

        $this->assertSame(2, DB::table('notifications')->where('source_id', $first->id)->count());
        $this->assertSame(2, DB::table('notifications')->where('source_id', $last->id)->count());
        $this->assertSame(0, DB::table('notifications')->whereIn('source_id', [$today->id, $later->id])->count());
        $this->assertDatabaseCount('notification_mail_claims', 4);
    }

    public function test_one_hour_range_includes_second_boundaries_across_midnight_and_overlapping_runs(): void
    {
        $start = Carbon::parse('2026-12-10 23:10:30', 'Asia/Tokyo');
        $this->travelTo($start);
        $expectations = [
            [-60, false], [0, false], [54 * 60, false], [55 * 60 - 1, false],
            [55 * 60, true], [60 * 60, true], [65 * 60, true], [65 * 60 + 1, false], [66 * 60, false],
        ];
        $meetings = [];
        foreach ($expectations as [$seconds, $eligible]) {
            $meeting = Meeting::factory()->create([
                'scheduled_at' => $start->copy()->addSeconds($seconds),
                'created_at' => now(),
            ]);
            $meetings[] = [$meeting, $eligible];
        }

        $this->artisan(self::COMMAND, ['--window' => 'one_hour_before'])->assertSuccessful();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));
        foreach ($meetings as [$meeting, $eligible]) {
            $this->assertSame($eligible ? 2 : 0, DB::table('notifications')->where('source_id', $meeting->id)->count());
        }
        $this->assertDatabaseCount('notification_mail_claims', 6);

        $overlap = $meetings[5][0];
        $this->travelTo($start->copy()->addMinutes(5));
        $this->artisan(self::COMMAND, ['--window' => 'one_hour_before'])->assertSuccessful();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));
        $this->assertSame(2, DB::table('notifications')->where('source_id', $overlap->id)->count());
        $this->assertSame(2, DB::table('notification_mail_claims')->where('source_id', $overlap->id)->count());
        $this->assertCount(10, Mail::getSymfonyTransport()->messages());
    }

    public function test_missing_and_invalid_window_exit_before_search_and_empty_run_succeeds(): void
    {
        $searched = false;
        DB::listen(static function (QueryExecuted $query) use (&$searched): void {
            if (str_contains($query->sql, '`meetings`')) {
                $searched = true;
            }
        });

        foreach ([[], ['--window' => ''], ['--window' => 'unknown']] as $options) {
            $this->artisan(self::COMMAND, $options)->assertExitCode(2);
            $this->assertFalse($searched);
        }

        $this->artisan(self::COMMAND, ['--window' => 'eve'])->assertSuccessful();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));
        $this->assertTrue($searched);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertCount(0, Mail::getSymfonyTransport()->messages());
    }

    public function test_scheduler_registers_two_independent_jst_events_without_running_them(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(
            static fn ($event) => str_contains($event->command, self::COMMAND)
        );

        $this->assertCount(2, $events);
        $eve = $events->sole(static fn ($event) => str_contains($event->command, '--window=eve'));
        $hour = $events->sole(static fn ($event) => str_contains($event->command, '--window=one_hour_before'));
        $this->assertSame('0 18 * * *', $eve->expression);
        $this->assertSame('*/5 * * * *', $hour->expression);
        $this->assertNotSame($eve->mutexName(), $hour->mutexName());
        foreach ([$eve, $hour] as $event) {
            $this->assertSame('Asia/Tokyo', $event->timezone);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertSame(5, $event->expiresAt);
        }
        $this->travelTo(Carbon::parse('2026-12-10 18:00:00', 'Asia/Tokyo'));
        $this->assertTrue($eve->isDue($this->app));
        $this->assertTrue($hour->isDue($this->app));
        $this->travel(1)->minute();
        $this->assertFalse($eve->isDue($this->app));
        $this->assertFalse($hour->isDue($this->app));
        $this->travel(4)->minutes();
        $this->assertFalse($eve->isDue($this->app));
        $this->assertTrue($hour->isDue($this->app));
    }

    public function test_later_chunks_are_processed_when_first_chunk_leaves_the_query(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->create();
        $tomorrow = now()->addDay()->startOfDay();
        $factory = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach);
        $meetings = collect(range(0, 100))->map(fn (int $i) => $factory->create([
            'scheduled_at' => $tomorrow->copy()->addMinutes($i),
        ]))->sortBy('id')->values();

        $drop = $meetings->take(100)->pluck('id')->all();
        $changed = false;
        DB::listen(function (QueryExecuted $query) use ($drop, &$changed): void {
            if (! $changed && str_contains($query->sql, 'from `meetings`') && str_contains($query->sql, 'limit 100')) {
                $changed = true;
                Meeting::query()->whereKey($drop)->update(['status' => MeetingStatus::Canceled]);
            }
        });

        $this->artisan(self::COMMAND, ['--window' => 'eve'])->assertSuccessful();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));

        $this->assertTrue($changed);
        $this->assertSame(2, DB::table('notifications')->where('source_id', $meetings->last()->id)->count());
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_mail_claims', 2);
    }
}
