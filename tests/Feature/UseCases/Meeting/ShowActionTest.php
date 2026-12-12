<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\Models\User;
use App\UseCases\Meeting\ShowAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use RuntimeException;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

class ShowActionTest extends TestCase
{
    use CreatesBusinessNotifications, RefreshDatabase;

    public function test_loads_meeting_details_and_returns_initial_response(): void
    {
        // Arrange
        $coach = User::factory()->coach()->inProgress()->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->create();

        $memo = MeetingMemo::factory()
            ->forMeeting($meeting)
            ->create();

        $renderCalls = [];
        $initialResponse = response('面談詳細');

        // Act
        $response = app(ShowAction::class)(
            $coach,
            $meeting,
            function (Meeting $displayedMeeting, bool $refreshBadge) use (
                $meeting,
                $memo,
                &$renderCalls,
                $initialResponse,
            ): Response {
                $renderCalls[] = $refreshBadge;

                $this->assertSame($meeting->id, $displayedMeeting->id);
                $this->assertTrue($displayedMeeting->relationLoaded('enrollment'));
                $this->assertTrue($displayedMeeting->enrollment->relationLoaded('certification'));
                $this->assertTrue($displayedMeeting->relationLoaded('coach'));
                $this->assertTrue($displayedMeeting->relationLoaded('student'));
                $this->assertTrue($displayedMeeting->relationLoaded('canceledBy'));
                $this->assertTrue($displayedMeeting->relationLoaded('meetingMemo'));
                $this->assertSame($memo->id, $displayedMeeting->meetingMemo->id);

                return $initialResponse;
            },
        );

        // Assert
        $this->assertSame([false], $renderCalls);
        $this->assertSame($initialResponse, $response);
    }

    public function test_marks_notification_as_read_after_initial_render(): void
    {
        // Arrange
        $coach = User::factory()->coach()->inProgress()->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->create();

        $notice = $this->notice(
            $coach,
            'meeting_reserved',
            $meeting->id,
        );

        $renderCalls = [];
        $updatedResponse = response('既読反映後の面談詳細');

        // Act
        $response = app(ShowAction::class)(
            $coach,
            $meeting,
            function (Meeting $displayedMeeting, bool $refreshBadge) use (
                $notice,
                &$renderCalls,
                $updatedResponse,
            ): Response {
                $renderCalls[] = $refreshBadge;

                if (! $refreshBadge) {
                    $this->assertNull($notice->fresh()->read_at);

                    return response('初回の面談詳細');
                }

                $this->assertNotNull($notice->fresh()->read_at);

                return $updatedResponse;
            },
        );

        // Assert
        $this->assertSame([false, true], $renderCalls);
        $this->assertNotNull($notice->fresh()->read_at);
        $this->assertSame($updatedResponse, $response);
    }

    public function test_leaves_notification_unread_when_initial_render_fails(): void
    {
        // Arrange
        $coach = User::factory()->coach()->inProgress()->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->create();

        $notice = $this->notice(
            $coach,
            'meeting_reserved',
            $meeting->id,
        );

        $renderCalls = [];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('初回描画の失敗');

        // Act
        try {
            app(ShowAction::class)(
                $coach,
                $meeting,
                function (Meeting $displayedMeeting, bool $refreshBadge) use (
                    &$renderCalls,
                ): Response {
                    $renderCalls[] = $refreshBadge;

                    throw new RuntimeException('初回描画の失敗');
                },
            );
        } finally {
            // Assert
            $this->assertSame([false], $renderCalls);
            $this->assertNull($notice->fresh()->read_at);
        }
    }

    public function test_rolls_back_read_status_when_second_render_fails(): void
    {
        // Arrange
        $coach = User::factory()->coach()->inProgress()->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->create();

        $notice = $this->notice(
            $coach,
            'meeting_reserved',
            $meeting->id,
        );

        $renderCalls = [];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('再描画の失敗');

        // Act
        try {
            app(ShowAction::class)(
                $coach,
                $meeting,
                function (Meeting $displayedMeeting, bool $refreshBadge) use (
                    $notice,
                    &$renderCalls,
                ): Response {
                    $renderCalls[] = $refreshBadge;

                    if (! $refreshBadge) {
                        $this->assertNull($notice->fresh()->read_at);

                        return response('初回の面談詳細');
                    }

                    $this->assertNotNull($notice->fresh()->read_at);

                    throw new RuntimeException('再描画の失敗');
                },
            );
        } finally {
            // Assert
            $this->assertSame([false, true], $renderCalls);
            $this->assertNull($notice->fresh()->read_at);
        }
    }
}
