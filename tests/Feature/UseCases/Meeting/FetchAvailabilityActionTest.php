<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\User;
use App\UseCases\Meeting\FetchAvailabilityAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FetchAvailabilityActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_available_slots_for_enrollment(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();

        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);

        CoachAvailability::factory()
            ->forCoach($coach)
            ->onDay(1)
            ->timeRange('09:00:00', '12:00:00')
            ->create();

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->for($certification)
            ->learning()
            ->create();

        $date = Carbon::parse('2026-06-01');

        // Act
        $slots = app(FetchAvailabilityAction::class)(
            $enrollment,
            $date,
        );

        // Assert
        $this->assertCount(3, $slots);

        $this->assertSame(
            ['09:00', '10:00', '11:00'],
            $slots->map(
                fn (array $slot) => $slot['slot_start']->format('H:i'),
            )->all(),
        );

        $this->assertSame(
            ['10:00', '11:00', '12:00'],
            $slots->map(
                fn (array $slot) => $slot['slot_end']->format('H:i'),
            )->all(),
        );

        $this->assertSame(
            [1, 1, 1],
            $slots->pluck('available_coach_count')->all(),
        );

        $this->assertTrue(
            $enrollment->relationLoaded('certification'),
        );
    }

    public function test_returns_empty_collection_when_no_coaches_are_assigned(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->for($certification)
            ->learning()
            ->create();

        // Act
        $slots = app(FetchAvailabilityAction::class)(
            $enrollment,
            Carbon::parse('2026-06-01'),
        );

        // Assert
        $this->assertTrue($slots->isEmpty());
    }
}
