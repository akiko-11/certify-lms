<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAsCoachAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexAsCoachActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_filtered_coach_meetings(): void
    {
        // Arrange
        $coach = User::factory()->coach()->create();
        $otherCoach = User::factory()->coach()->create();

        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->learning()
            ->create();

        $otherEnrollment = Enrollment::factory()
            ->for($otherStudent, 'user')
            ->learning()
            ->create();

        $first = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->addDays(2)->startOfHour(),
            ]);

        $second = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->forEnrollment($otherEnrollment)
            ->create([
                'scheduled_at' => now()->addDays(3)->startOfHour(),
            ]);

        $completed = Meeting::factory()
            ->completed()
            ->forCoach($coach)
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->subDays(2)->startOfHour(),
            ]);

        $canceled = Meeting::factory()
            ->canceled()
            ->forCoach($coach)
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->subDays(3)->startOfHour(),
            ]);

        Meeting::factory()
            ->reserved()
            ->forCoach($otherCoach)
            ->forEnrollment($enrollment)
            ->create();

        $action = app(IndexAsCoachAction::class);

        // Act / Assert: upcoming
        $result = $action($coach, 'upcoming');

        $this->assertSame(
            [$first->id, $second->id],
            $result['meetings']->pluck('id')->all(),
        );
        $this->assertSame('upcoming', $result['filter']);
        $this->assertSame(20, $result['meetings']->perPage());
        $this->assertNull($result['studentFilter']);
        $this->assertNull($result['enrollmentFilter']);

        $meeting = $result['meetings']->items()[0];

        $this->assertTrue($meeting->relationLoaded('student'));
        $this->assertTrue($meeting->relationLoaded('enrollment'));
        $this->assertTrue(
            $meeting->enrollment->relationLoaded('certification'),
        );

        // past
        $result = $action($coach, 'past');

        $this->assertSame(
            [$completed->id, $canceled->id],
            $result['meetings']->pluck('id')->all(),
        );

        // all
        $result = $action($coach, 'all');

        $this->assertSame(
            [$second->id, $first->id, $completed->id, $canceled->id],
            $result['meetings']->pluck('id')->all(),
        );

        // 受講生による絞り込み
        $result = $action($coach, 'upcoming', $student->id);

        $this->assertSame(
            [$first->id],
            $result['meetings']->pluck('id')->all(),
        );
        $this->assertSame($student->id, $result['studentFilter']);

        // 受講登録による絞り込み
        $result = $action(
            $coach,
            'upcoming',
            null,
            $otherEnrollment->id,
        );

        $this->assertSame(
            [$second->id],
            $result['meetings']->pluck('id')->all(),
        );
        $this->assertSame(
            $otherEnrollment->id,
            $result['enrollmentFilter'],
        );

        // 両方の絞り込み条件を指定
        $result = $action(
            $coach,
            'upcoming',
            $student->id,
            $otherEnrollment->id,
        );

        $this->assertTrue($result['meetings']->isEmpty());
    }
}
