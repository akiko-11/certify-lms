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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
