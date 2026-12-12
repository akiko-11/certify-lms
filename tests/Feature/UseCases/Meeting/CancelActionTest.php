<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CancelActionTest extends TestCase
{
    use RefreshDatabase;

    private function createReservedMeeting(): Meeting
    {
        $student = User::factory()->student()->inProgress()->create([
            'max_meetings' => 3,
        ]);

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->learning()
            ->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forEnrollment($enrollment)
            ->create([
                'scheduled_at' => now()->addDay()->startOfHour(),
            ]);

        $transaction = app(ConsumeQuotaAction::class)(
            $student,
            $meeting->id,
        );

        $meeting->update([
            'meeting_quota_transaction_id' => $transaction->id,
        ]);

        return $meeting;
    }

    public function test_cancels_meeting_and_refunds_quota(): void
    {
        // Arrange
        $meeting = $this->createReservedMeeting();
        $student = $meeting->student;
        $quotaService = app(MeetingQuotaService::class);

        $this->assertSame(2, $quotaService->remaining($student));

        // Act
        app(CancelAction::class)($meeting, $student);

        // Assert
        $meeting->refresh();

        $this->assertSame(MeetingStatus::Canceled, $meeting->status);
        $this->assertSame($student->id, $meeting->canceled_by_user_id);
        $this->assertNotNull($meeting->canceled_at);

        $this->assertSame(3, $quotaService->remaining($student));

        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'type' => 'refunded',
            'amount' => 1,
            'related_meeting_id' => $meeting->id,
        ]);
    }

    public function test_rejects_duplicate_cancellation(): void
    {
        // Arrange
        $meeting = $this->createReservedMeeting();
        $student = $meeting->student;
        $action = app(CancelAction::class);

        $action($meeting, $student);

        $this->expectException(
            MeetingStatusTransitionException::class,
        );

        // Act
        try {
            $action($meeting, $student);
        } finally {
            // Assert
            $this->assertSame(
                1,
                MeetingQuotaTransaction::query()
                    ->where('related_meeting_id', $meeting->id)
                    ->where('type', MeetingQuotaTransactionType::Refunded)
                    ->count(),
            );
        }
    }

    public function test_rejects_cancellation_after_start_time(): void
    {
        // Arrange
        $meeting = $this->createReservedMeeting();

        $meeting->update([
            'scheduled_at' => now()->subHour()->startOfHour(),
        ]);

        $this->expectException(
            MeetingAlreadyStartedException::class,
        );

        // Act
        try {
            app(CancelAction::class)($meeting, $meeting->student);
        } finally {
            // Assert
            $this->assertSame(
                MeetingStatus::Reserved,
                $meeting->refresh()->status,
            );

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'related_meeting_id' => $meeting->id,
                'type' => 'refunded',
            ]);
        }
    }

    public function test_rolls_back_cancellation_when_refund_fails(): void
    {
        // Arrange
        $meeting = $this->createReservedMeeting();
        $student = $meeting->student;

        MeetingQuotaTransaction::created(
            function (MeetingQuotaTransaction $transaction) use ($meeting): void {
                if (
                    $transaction->related_meeting_id === $meeting->id
                    && $transaction->type === MeetingQuotaTransactionType::Refunded
                ) {
                    throw new RuntimeException('返却処理の失敗');
                }
            },
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('返却処理の失敗');

        // Act
        try {
            app(CancelAction::class)($meeting, $student);
        } finally {
            // Assert
            $meeting->refresh();

            $this->assertSame(MeetingStatus::Reserved, $meeting->status);
            $this->assertNull($meeting->canceled_by_user_id);
            $this->assertNull($meeting->canceled_at);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'related_meeting_id' => $meeting->id,
                'type' => 'refunded',
            ]);

            $this->assertSame(
                2,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }
}
