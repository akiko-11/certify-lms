<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\UseCases\Meeting\UpsertMemoAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpsertMemoActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_memo_for_reserved_meeting(): void
    {
        // Arrange
        $meeting = Meeting::factory()->reserved()->create();

        // Act
        app(UpsertMemoAction::class)($meeting, '面談前のメモ');

        // Assert
        $this->assertDatabaseHas('meeting_memos', [
            'meeting_id' => $meeting->id,
            'body' => '面談前のメモ',
        ]);
    }

    public function test_updates_existing_memo_without_duplication(): void
    {
        // Arrange
        $meeting = Meeting::factory()->reserved()->create();

        $memo = MeetingMemo::factory()
            ->forMeeting($meeting)
            ->create(['body' => '更新前のメモ']);

        // Act
        app(UpsertMemoAction::class)($meeting, '更新後のメモ');

        // Assert
        $this->assertSame(
            '更新後のメモ',
            $memo->refresh()->body,
        );

        $this->assertSame(
            1,
            MeetingMemo::query()
                ->where('meeting_id', $meeting->id)
                ->count(),
        );
    }

    public function test_creates_memo_for_completed_meeting(): void
    {
        // Arrange
        $meeting = Meeting::factory()->completed()->create();

        // Act
        app(UpsertMemoAction::class)($meeting, '面談後のメモ');

        // Assert
        $this->assertDatabaseHas('meeting_memos', [
            'meeting_id' => $meeting->id,
            'body' => '面談後のメモ',
        ]);
    }

    public function test_rejects_memo_for_canceled_meeting(): void
    {
        // Arrange
        $meeting = Meeting::factory()->canceled()->create();

        $this->expectException(
            MeetingStatusTransitionException::class,
        );

        // Act
        try {
            app(UpsertMemoAction::class)($meeting, '保存不可のメモ');
        } finally {
            // Assert
            $this->assertDatabaseMissing('meeting_memos', [
                'meeting_id' => $meeting->id,
            ]);
        }
    }
}
