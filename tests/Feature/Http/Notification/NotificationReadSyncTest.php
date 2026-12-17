<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Services\UserWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

final class NotificationReadSyncTest extends TestCase
{
    use CreatesBusinessNotifications, RefreshDatabase;

    public function test_canceled_meeting_marks_both_displayed_types_but_not_other_meetings(): void
    {
        $user = User::factory()->coach()->create();
        $meeting = Meeting::factory()->canceled()->forCoach($user)->create();
        $reservation = $this->notice($user, 'meeting_reserved', $meeting->id);
        $cancellation = $this->notice($user, 'meeting_canceled', $meeting->id);
        $outside = $this->notice($user, 'meeting_canceled', Meeting::factory()->forCoach($user)->create()->id);
        $this->actingAs($user)->get(route('coach.meetings.index'))->assertOk();
        $this->assertNull($cancellation->fresh()->read_at);
        $this->get(route('meetings.show', $meeting))->assertOk();
        $this->assertNotNull($reservation->fresh()->read_at);
        $this->assertNotNull($cancellation->fresh()->read_at);
        $this->assertNull($outside->fresh()->read_at);
    }

    public function test_reminders_follow_meeting_visibility_and_only_the_displayed_meeting_is_read(): void
    {
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->canceled()->forCoach($coach)->create();
        $otherMeeting = Meeting::factory()->forCoach($coach)->create();
        $eve = $this->notice($coach, 'meeting_reminder_eve', $meeting->id);
        $hour = $this->notice($coach, 'meeting_reminder_one_hour_before', $meeting->id);
        $outside = $this->notice($coach, 'meeting_reminder_eve', $otherMeeting->id);
        $otherUser = $this->notice($meeting->student, 'meeting_reminder_eve', $meeting->id);

        $this->actingAs(User::factory()->coach()->create())->get(route('meetings.show', $meeting))->assertForbidden();
        $this->assertNull($eve->fresh()->read_at);

        $this->actingAs($coach)->get(route('coach.meetings.index'))->assertOk();
        $this->assertNull($eve->fresh()->read_at);
        $this->get('/notifications')->assertOk()->assertViewHas('unreadCount', 3)->assertSee('通知 (3 件未読)');
        $this->get(route('meetings.show', $meeting))->assertOk()->assertSee('キャンセル日時');
        $readAt = $eve->fresh()->read_at;
        $this->assertNotNull($readAt);
        $this->assertNotNull($hour->fresh()->read_at);
        $this->assertNull($outside->fresh()->read_at);
        $this->assertNull($otherUser->fresh()->read_at);

        $this->travel(2)->minutes();
        $this->get(route('meetings.show', $meeting))->assertOk();
        $this->assertEquals($readAt, $eve->fresh()->read_at);
    }

    public function test_reminder_individual_and_bulk_read_respect_lost_meeting_access(): void
    {
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forCoach($coach)->create();
        $eve = $this->notice($coach, 'meeting_reminder_eve', $meeting->id);
        $hour = $this->notice($coach, 'meeting_reminder_one_hour_before', $meeting->id);
        $hiddenMeeting = Meeting::factory()->forCoach($coach)->create();
        $hidden = $this->notice($coach, 'meeting_reminder_eve', $hiddenMeeting->id);
        $hiddenMeeting->update(['coach_id' => User::factory()->coach()->create()->id]);

        $this->actingAs($coach)->get('/notifications')->assertOk()->assertViewHas('unreadCount', 2);
        $this->post(route('notifications.markAsRead', $hidden))->assertRedirect('/notifications')
            ->assertSessionHas('error', '対象の情報を確認できません。');
        $this->assertNull($hidden->fresh()->read_at);

        $this->post(route('notifications.markAsRead', $eve))->assertRedirect(route('meetings.show', $meeting));
        $readAt = $eve->fresh()->read_at;
        $this->assertNotNull($readAt);
        $this->assertNull($hour->fresh()->read_at);
        $this->travel(2)->minutes();
        $this->post(route('notifications.markAllAsRead'))->assertRedirect('/notifications');
        $this->assertEquals($readAt, $eve->fresh()->read_at);
        $this->assertNotNull($hour->fresh()->read_at);
        $this->assertNull($hidden->fresh()->read_at);
    }

    public function test_reminder_inserted_after_the_detail_snapshot_stays_unread(): void
    {
        $meeting = Meeting::factory()->create();
        $coach = $meeting->coach;
        $eve = $this->notice($coach, 'meeting_reminder_eve', $meeting->id);
        $late = null;
        DB::connection()->beforeExecuting(function (string $sql) use ($coach, $meeting, &$late): void {
            if ($late === null && str_starts_with($sql, 'update `notifications`')) {
                $late = $this->notice($coach, 'meeting_reminder_one_hour_before', $meeting->id);
            }
        });

        $this->actingAs($coach)->get(route('meetings.show', $meeting))->assertOk();

        $this->assertNotNull($eve->fresh()->read_at);
        $this->assertNotNull($late);
        $this->assertNull($late->fresh()->read_at);
    }

    #[DataProvider('meetingSides')]
    public function test_meeting_detail_only_exposes_a_withdrawn_participant_to_authorized_viewers(string $withdrawnSide): void
    {
        $meeting = Meeting::factory()->create();
        $withdrawn = $meeting->{$withdrawnSide};
        $viewer = $withdrawnSide === 'student' ? $meeting->coach : $meeting->student;
        $notice = $this->notice($viewer, 'meeting_reminder_eve', $meeting->id);
        DB::transaction(fn () => app(UserWithdrawalService::class)->withdraw($withdrawn));

        $target = route('meetings.show', $meeting);
        $this->actingAs(User::factory()->student()->create())->get($target)->assertForbidden()->assertDontSee($withdrawn->name);
        $this->assertNull($notice->fresh()->read_at);
        $this->withoutExceptionHandling();
        $this->actingAs($viewer)->get($target)->assertOk()->assertSee($withdrawn->name);
        $this->assertNotNull($notice->fresh()->read_at);
    }

    public static function meetingSides(): array
    {
        return [['student'], ['coach']];
    }

    public function test_reminder_mail_link_requires_login_before_the_detail_can_mark_it_read(): void
    {
        $meeting = Meeting::factory()->create();
        $coach = $meeting->coach;
        $coach->update(['password' => Hash::make('test-password')]);
        $notice = $this->notice($coach, 'meeting_reminder_one_hour_before', $meeting->id);
        $target = route('meetings.show', $meeting);

        $this->get($target)->assertRedirect('/login');
        $this->post('/login', ['email' => $coach->email, 'password' => 'test-password'])->assertRedirect($target);
        $this->assertNull($notice->fresh()->read_at);
        $this->get($target)->assertOk();
        $this->assertNotNull($notice->fresh()->read_at);
    }

    public function test_chat_only_reads_notifications_for_messages_in_the_rendered_collection(): void
    {
        $user = User::factory()->student()->create();
        $room = ChatRoom::factory()->create();
        $member = ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $user->id]);
        $first = ChatMessage::factory()->create(['chat_room_id' => $room->id]);
        $notification = $this->notice($user, 'chat_message_received', $first->id, ['chat_room_id' => $room->id]);
        $late = null;
        DB::connection()->beforeExecuting(function (string $sql) use ($room, $user, &$late): void {
            if ($late === null && str_starts_with($sql, 'update `chat_members`')) {
                $message = ChatMessage::factory()->create(['chat_room_id' => $room->id, 'body' => '未表示の投稿']);
                $late = $this->notice($user, 'chat_message_received', $message->id, ['chat_room_id' => $room->id]);
            }
        });

        $this->actingAs($user)->get(route('chat.show', $room))->assertOk()
            ->assertViewHas('messages', fn ($messages) => ! $messages->contains('body', '未表示の投稿'));
        $this->assertNotNull($notification->fresh()->read_at);
        $this->assertDatabaseHas('notification_views', ['source_id' => $first->id, 'user_id' => $user->id]);
        $this->assertNotNull($late);
        $this->assertNull($late->fresh()->read_at);
        $marker = $member->fresh()->last_read_at;
        $this->travel(5)->minutes();
        $this->post('/notifications/read-all')->assertRedirect('/notifications');
        $this->assertEquals($marker, $member->fresh()->last_read_at);
    }

    public function test_qa_detail_marks_only_displayed_replies_and_never_for_an_unauthorized_view(): void
    {
        $student = User::factory()->student()->create();
        $thread = QaThread::factory()->create(['user_id' => $student->id]);
        $reply = QaReply::factory()->create(['qa_thread_id' => $thread->id]);
        $other = QaReply::factory()->create();
        $notice = $this->notice($student, 'qa_reply_received', $reply->id, ['qa_thread_id' => $thread->id, 'qa_reply_id' => $reply->id]);
        $outside = $this->notice($student, 'qa_reply_received', $other->id, ['qa_thread_id' => $other->qa_thread_id, 'qa_reply_id' => $other->id]);
        $this->actingAs(User::factory()->coach()->create())->get(route('qa-board.show', $thread))->assertForbidden();
        $this->assertNull($notice->fresh()->read_at);
        $this->actingAs($student)->get(route('qa-board.show', $thread))->assertOk();
        $this->assertNotNull($notice->fresh()->read_at);
        $this->assertNull($outside->fresh()->read_at);
        $this->assertDatabaseHas('notification_views', ['source_id' => $reply->id, 'user_id' => $student->id]);
    }

    public function test_chat_render_failure_does_not_persist_receipt(): void
    {
        $user = User::factory()->student()->create();
        $room = ChatRoom::factory()->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $user->id]);
        $message = ChatMessage::factory()->create(['chat_room_id' => $room->id]);

        view()->composer('chat-room.show', static fn () => throw new RuntimeException('Chat render fixture'));
        $this->actingAs($user)->get(route('chat.show', $room))->assertServerError();
        $this->assertDatabaseMissing('notification_views', ['source_id' => $message->id]);
    }

    public function test_qa_render_failure_does_not_persist_receipt(): void
    {
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->create(['qa_thread_id' => $thread->id]);

        view()->composer('qa-thread.show', static fn () => throw new RuntimeException('Q&A render fixture'));
        $this->actingAs($thread->user)->get(route('qa-board.show', $thread))->assertServerError();
        $this->assertDatabaseMissing('notification_views', ['source_id' => $reply->id]);
    }

    public function test_mail_link_uses_intended_login_and_only_the_detail_marks_read(): void
    {
        $user = User::factory()->coach()->create(['password' => Hash::make('test-password')]);
        $meeting = Meeting::factory()->forCoach($user)->create();
        $notice = $this->notice($user, 'meeting_reserved', $meeting->id);
        $target = route('meetings.show', $meeting);

        $this->get($target)->assertRedirect('/login');
        $this->assertNull($notice->fresh()->read_at);
        $this->post('/login', ['email' => $user->email, 'password' => 'test-password'])->assertRedirect($target);
        $this->assertNull($notice->fresh()->read_at);
        $this->get($target)->assertOk();
        $this->assertNotNull($notice->fresh()->read_at);
    }

    public function test_meeting_does_not_mark_a_notification_inserted_after_the_snapshot(): void
    {
        $user = User::factory()->coach()->create();
        $meeting = Meeting::factory()->canceled()->forCoach($user)->create();
        $reservation = $this->notice($user, 'meeting_reserved', $meeting->id);
        $late = null;
        DB::connection()->beforeExecuting(function (string $sql) use ($meeting, $user, &$late): void {
            if ($late === null && str_starts_with($sql, 'update `notifications`')) {
                $late = $this->notice($user, 'meeting_canceled', $meeting->id);
            }
        });

        $this->actingAs($user)->get(route('meetings.show', $meeting))->assertOk();
        $this->assertNotNull($reservation->fresh()->read_at);
        $this->assertNotNull($late);
        $this->assertNull($late->fresh()->read_at);
    }

    public function test_failed_meeting_relation_load_keeps_reminder_unread(): void
    {
        $meeting = Meeting::factory()->create();
        $notice = $this->notice($meeting->coach, 'meeting_reminder_eve', $meeting->id);
        $failed = false;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$failed): void {
            if (str_contains($sql, 'from `enrollments`')) {
                $failed = true;
                throw new RuntimeException('Simulated meeting enrollment lookup failure');
            }
        });

        $this->actingAs($meeting->coach)->get(route('meetings.show', $meeting))->assertServerError();

        $this->assertTrue($failed);
        $this->assertNull($notice->fresh()->read_at);
    }

    public function test_failed_meeting_render_keeps_reminder_unread(): void
    {
        $meeting = Meeting::factory()->create();
        $notice = $this->notice($meeting->coach, 'meeting_reminder_eve', $meeting->id);
        $rendered = false;
        View::composer('meeting.show', static function () use (&$rendered): void {
            $rendered = true;
            throw new RuntimeException('Simulated meeting view failure');
        });

        $this->actingAs($meeting->coach)->get(route('meetings.show', $meeting))->assertServerError();

        $this->assertTrue($rendered);
        $this->assertNull($notice->fresh()->read_at);
    }

    public function test_failure_rendering_the_updated_badge_rolls_back_meeting_read_markers(): void
    {
        $meeting = Meeting::factory()->create();
        $notice = $this->notice($meeting->coach, 'meeting_reminder_eve', $meeting->id);
        $renders = 0;
        View::composer('meeting.show', static function () use (&$renders): void {
            if (++$renders === 2) {
                throw new RuntimeException('Simulated failure rendering the updated badge');
            }
        });

        $this->actingAs($meeting->coach)->get(route('meetings.show', $meeting))->assertServerError();

        $this->assertSame(2, $renders);
        $this->assertNull($notice->fresh()->read_at);
    }

    public function test_successful_meeting_detail_displays_the_badge_after_marking_read(): void
    {
        $meeting = Meeting::factory()->create();
        $coach = $meeting->coach;
        $notice = $this->notice($coach, 'meeting_reminder_eve', $meeting->id);
        $other = $this->notice($coach, 'meeting_reminder_eve', Meeting::factory()->forCoach($coach)->create()->id);

        $this->actingAs($coach)->get(route('meetings.show', $meeting))->assertOk()
            ->assertSee('通知 (1 件未読)')->assertDontSee('通知 (2 件未読)');

        $this->assertNotNull($notice->fresh()->read_at);
        $this->assertNull($other->fresh()->read_at);
    }

    public function test_failed_notification_update_does_not_break_the_meeting_detail(): void
    {
        $user = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forCoach($user)->create();
        $notice = $this->notice($user, 'meeting_reserved', $meeting->id);
        $attempted = false;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$attempted): void {
            if (str_starts_with($sql, 'update `notifications`')) {
                $attempted = true;
                throw new RuntimeException('Simulated read sync failure');
            }
        });

        $this->actingAs($user)->get(route('meetings.show', $meeting))->assertOk();
        $this->assertTrue($attempted);
        $this->assertNull($notice->fresh()->read_at);
    }
}
