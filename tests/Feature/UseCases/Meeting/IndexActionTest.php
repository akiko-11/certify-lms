<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_filtered_student_meetings(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create([
            'max_meetings' => 3,
        ]);

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->learning()
            ->create();

        $upcoming = Meeting::factory()
            ->reserved()
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->addDays(3)->startOfHour(),
            ]);

        $completed = Meeting::factory()
            ->completed()
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->subDays(2)->startOfHour(),
            ]);

        $canceled = Meeting::factory()
            ->canceled()
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->subDays(3)->startOfHour(),
            ]);

        Meeting::factory()->reserved()->create();

        $action = app(IndexAction::class);

        // Act / Assert
        $result = $action($student, 'upcoming');

        $this->assertSame(
            [$upcoming->id],
            $result['meetings']->pluck('id')->all(),
        );
        $this->assertSame('upcoming', $result['filter']);
        $this->assertSame(3, $result['meetingsRemaining']);
        $this->assertSame(20, $result['meetings']->perPage());

        $meeting = $result['meetings']->items()[0];

        $this->assertTrue($meeting->relationLoaded('coach'));
        $this->assertTrue($meeting->relationLoaded('enrollment'));
        $this->assertTrue(
            $meeting->enrollment->relationLoaded('certification'),
        );

        $result = $action($student, 'past');

        $this->assertSame(
            [$completed->id, $canceled->id],
            $result['meetings']->pluck('id')->all(),
        );
        $this->assertSame('past', $result['filter']);

        $result = $action($student, 'all');

        $this->assertSame(
            [$upcoming->id, $completed->id, $canceled->id],
            $result['meetings']->pluck('id')->all(),
        );
        $this->assertSame('all', $result['filter']);
    }
}
