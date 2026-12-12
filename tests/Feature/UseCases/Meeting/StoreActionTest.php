<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\StoreAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class StoreActionTest extends TestCase
{
    use RefreshDatabase;

    private function prepareReservation(int $maxMeetings = 3): array
    {
        $student = User::factory()->student()->inProgress()->create([
            'max_meetings' => $maxMeetings,
        ]);

        $admin = User::factory()->admin()->create();

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);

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
            ->timeRange('09:00:00', '18:00:00')
            ->create();

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->for($certification)
            ->learning()
            ->create();

        $scheduledAt = now()
            ->startOfDay()
            ->next(Carbon::MONDAY)
            ->setTime(10, 0);

        return [$enrollment, $student, $coach, $scheduledAt];
    }

    public function test_creates_meeting_and_consumes_quota(): void
    {
        // Arrange
        [$enrollment, $student, $coach, $scheduledAt] =
            $this->prepareReservation();

        $quotaService = app(MeetingQuotaService::class);

        $this->assertSame(3, $quotaService->remaining($student));

        // Act
        $meeting = app(StoreAction::class)(
            $enrollment,
            $scheduledAt,
            '相談したい',
        );

        // Assert
        $this->assertSame($enrollment->id, $meeting->enrollment_id);
        $this->assertSame($student->id, $meeting->student_id);
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);

        $this->assertTrue(
            $meeting->scheduled_at->equalTo($scheduledAt),
        );

        $this->assertSame('相談したい', $meeting->topic);

        $this->assertSame(
            $coach->meeting_url,
            $meeting->meeting_url_snapshot,
        );

        $this->assertNotNull(
            $meeting->meeting_quota_transaction_id,
        );

        $this->assertDatabaseHas('meetings', [
            'id' => $meeting->id,
            'status' => MeetingStatus::Reserved->value,
        ]);

        $this->assertDatabaseHas('meeting_quota_transactions', [
            'id' => $meeting->meeting_quota_transaction_id,
            'user_id' => $student->id,
            'type' => 'consumed',
            'amount' => -1,
            'related_meeting_id' => $meeting->id,
        ]);

        $this->assertSame(2, $quotaService->remaining($student));
    }

    public function test_rejects_reservation_when_quota_is_insufficient(): void
    {
        // Arrange
        [$enrollment, $student, , $scheduledAt] =
            $this->prepareReservation(0);

        $this->expectException(
            InsufficientMeetingQuotaException::class,
        );

        // Act
        try {
            app(StoreAction::class)(
                $enrollment,
                $scheduledAt,
                '相談したい',
            );
        } finally {
            // Assert
            $this->assertDatabaseMissing('meetings', [
                'enrollment_id' => $enrollment->id,
            ]);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'user_id' => $student->id,
                'type' => 'consumed',
            ]);

            $this->assertSame(
                0,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }

    public function test_rejects_reservation_outside_availability(): void
    {
        // Arrange
        [$enrollment, $student, , $scheduledAt] =
            $this->prepareReservation();

        $scheduledAt->setTime(20, 0);

        $this->expectException(
            MeetingOutOfAvailabilityException::class,
        );

        // Act
        try {
            app(StoreAction::class)(
                $enrollment,
                $scheduledAt,
                '相談したい',
            );
        } finally {
            // Assert
            $this->assertDatabaseMissing('meetings', [
                'enrollment_id' => $enrollment->id,
            ]);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'user_id' => $student->id,
                'type' => 'consumed',
            ]);

            $this->assertSame(
                3,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }

    public function test_rolls_back_reservation_when_quota_consumption_fails(): void
    {
        // Arrange
        [$enrollment, $student, , $scheduledAt] =
            $this->prepareReservation();

        MeetingQuotaTransaction::created(
            function (MeetingQuotaTransaction $transaction) use ($student): void {
                if (
                    $transaction->user_id === $student->id
                    && $transaction->type === MeetingQuotaTransactionType::Consumed
                ) {
                    throw new RuntimeException('消費処理の失敗');
                }
            },
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('消費処理の失敗');

        // Act
        try {
            app(StoreAction::class)(
                $enrollment,
                $scheduledAt,
                '相談したい',
            );
        } finally {
            // Assert
            $this->assertDatabaseMissing('meetings', [
                'enrollment_id' => $enrollment->id,
            ]);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'user_id' => $student->id,
                'type' => 'consumed',
            ]);

            $this->assertSame(
                3,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }
}
