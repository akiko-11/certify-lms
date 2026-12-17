<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MeetingSlotConstraintTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('occupiedStatusPairs')]
    public function test_rejects_two_occupied_meetings_in_the_same_slot(MeetingStatus $existing, MeetingStatus $new): void
    {
        $coach = User::factory()->coach()->create();
        $scheduledAt = now()->addDay()->startOfHour();
        $meeting = Meeting::factory()->forCoach($coach)->create([
            'scheduled_at' => $scheduledAt,
        ]);
        $meeting->update(['status' => $existing]);

        $this->assertSlotConflict(fn () => Meeting::factory()->forCoach($coach)->create([
            'scheduled_at' => $scheduledAt,
            'status' => $new,
        ]));
        $this->assertDatabaseCount('meetings', 1);
    }

    public static function occupiedStatusPairs(): array
    {
        return [
            'reserved then reserved' => [MeetingStatus::Reserved, MeetingStatus::Reserved],
            'reserved then completed' => [MeetingStatus::Reserved, MeetingStatus::Completed],
            'completed then reserved' => [MeetingStatus::Completed, MeetingStatus::Reserved],
            'completed then completed' => [MeetingStatus::Completed, MeetingStatus::Completed],
        ];
    }

    public function test_allows_canceled_history_and_distinct_coach_or_time(): void
    {
        $coach = User::factory()->coach()->create();
        $scheduledAt = now()->addDay()->startOfHour();
        $slot = ['scheduled_at' => $scheduledAt];

        Meeting::factory()->canceled()->forCoach($coach)->count(2)->create($slot);
        $reserved = Meeting::factory()->forCoach($coach)->create($slot);
        Meeting::factory()->forCoach($coach)->create(['scheduled_at' => $scheduledAt->copy()->addHour()]);
        Meeting::factory()->create($slot);

        $this->assertDatabaseCount('meetings', 5);
        $this->assertSame(2, Meeting::query()->where('coach_id', $coach->id)
            ->where('scheduled_at', $scheduledAt)->where('status', MeetingStatus::Canceled)->count());
        $this->assertSame(MeetingStatus::Reserved, $reserved->refresh()->status);
    }

    public function test_status_transition_keeps_completed_slots_occupied_and_releases_canceled_slots(): void
    {
        $coach = User::factory()->coach()->create();
        $slot = ['scheduled_at' => now()->addDay()->startOfHour()];
        $factory = Meeting::factory()->forCoach($coach);
        $first = $factory->create($slot);
        $first->update(['status' => MeetingStatus::Canceled]);
        $second = $factory->create($slot);
        $second->update(['status' => MeetingStatus::Completed]);

        $this->assertSlotConflict(fn () => $factory->create($slot));
        $this->assertSame(MeetingStatus::Canceled, $first->refresh()->status);
        $this->assertSame(MeetingStatus::Completed, $second->refresh()->status);
    }

    private function assertSlotConflict(callable $insert): void
    {
        try {
            $insert();
            $this->fail('Expected MySQL to reject a second occupied meeting in the same coach slot.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertSame(1062, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString('meetings_active_slot_unique', $exception->errorInfo[2]);
        }
    }
}
