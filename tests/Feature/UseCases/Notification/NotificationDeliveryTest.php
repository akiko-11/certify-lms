<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Notification;

use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\UseCases\Chat\StoreMessageAction;
use App\UseCases\QaReply\StoreAction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\TestCase;

final class NotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_notifies_every_eligible_member_including_former_coach_only_once(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $sender = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $former = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $invited = User::factory()->coach()->invited()->create();
        $graduated = User::factory()->coach()->graduated()->create();
        $withdrawn = User::factory()->coach()->create();
        $room = ChatRoom::factory()->create();
        foreach ([$sender, $coach, $former, $admin, $invited, $graduated, $withdrawn] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }
        $withdrawn->delete();
        $message = app(StoreMessageAction::class)($sender, $room, ['body' => 'チャット本文全文']);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_mail_claims', 2);
        foreach ([$coach, $former] as $recipient) {
            $this->assertDatabaseHas('notifications', ['notifiable_id' => $recipient->id, 'chat_room_id' => $room->id, 'source_id' => $message->id]);
            Notification::assertSentToTimes($recipient, BusinessNotificationMail::class, 1);
        }
        Notification::assertSentTo($former, BusinessNotificationMail::class, function ($notification, $channels) use ($former, $room, $sender): bool {
            $mail = $notification->toMail($former);
            $this->assertSame(['mail'], $channels);
            $this->assertSame('【Certify LMS】新しいメッセージが届きました', $mail->subject);
            $this->assertSame([$sender->name.'さんからメッセージが届きました。'], $mail->introLines);
            $this->assertSame(route('chat.show', $room), $mail->actionUrl);

            return true;
        });
    }

    public function test_reservation_and_cancellation_send_to_opposite_participants(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, ['assigned_by_user_id' => $admin->id, 'assigned_at' => now()]);
        $enrollment = Enrollment::factory()->learning()->create(['user_id' => $student->id, 'certification_id' => $certification->id]);
        $at = now()->addDay()->setTime(10, 0);
        CoachAvailability::factory()->forCoach($coach)->onDay($at->dayOfWeek)->timeRange('09:00:00', '18:00:00')->create();

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $at->format('Y-m-d\TH:i:s'), 'topic' => '相談',
        ])->assertSessionHas('success');
        $meeting = Meeting::query()->where('enrollment_id', $enrollment->id)->sole();
        $this->actingAs($coach)->post(route('meetings.cancel', $meeting))->assertSessionHas('success');
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $coach->id, 'type' => 'meeting_reserved', 'source_id' => $meeting->id]);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $student->id, 'type' => 'meeting_canceled', 'source_id' => $meeting->id]);
        Notification::assertSentTo($student, BusinessNotificationMail::class, fn ($notification) => in_array(
            '面談日時：'.$at->format('Y-m-d H:i'), $notification->toMail($student)->introLines, true
        ));
    }

    public function test_reply_notification_waits_for_commit_and_excludes_self_replies(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $student = User::factory()->student()->create();
        $answerer = User::factory()->student()->create();
        $thread = QaThread::factory()->create(['user_id' => $student->id]);
        $action = app(StoreAction::class);
        DB::beginTransaction();
        $rolledBack = $action($thread, $answerer, ['body' => 'ロールバック']);
        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
        DB::rollBack();
        $this->assertModelMissing($rolledBack);
        $this->assertDatabaseCount('notification_mail_claims', 0);

        $action($thread, $student, ['body' => '自己回答']);
        Notification::assertNothingSent();
        DB::beginTransaction();
        $reply = $action($thread, $answerer, ['body' => '回答本文全文']);
        Notification::assertNothingSent();
        DB::commit();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $student->id, 'qa_reply_id' => $reply->id]);
        Notification::assertSentToTimes($student, BusinessNotificationMail::class, 1);
    }

    public function test_in_app_insert_failure_still_attempts_email_and_keeps_other_recipients(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $sender = User::factory()->student()->create();
        $failed = User::factory()->coach()->create();
        $other = User::factory()->coach()->create();
        $room = ChatRoom::factory()->create();
        foreach ([$failed, $other] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($failed): void {
            if (str_starts_with($sql, 'insert into `notifications`') && in_array($failed->id, $bindings, true)) {
                throw new RuntimeException('Simulated notification write failure');
            }
        });
        app(StoreMessageAction::class)($sender, $room, ['body' => 'テスト']);
        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain(), 'DeliverNotificationJob', RuntimeException::class
        );
        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $other->id]);
        Notification::assertSentToTimes($failed, BusinessNotificationMail::class, 1);
        Notification::assertSentToTimes($other, BusinessNotificationMail::class, 1);
    }

    public function test_claim_write_failure_preserves_in_app_notification_and_does_not_send_email(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $thread = QaThread::factory()->create();
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'insert into `notification_mail_claims`')) {
                throw new RuntimeException('Simulated claim write failure');
            }
        });
        $reply = app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => 'テスト']);
        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain(), 'DeliverNotificationJob', RuntimeException::class
        );
        $this->assertDatabaseHas('notifications', ['source_id' => $reply->id]);
        $this->assertDatabaseCount('notification_mail_claims', 0);
        Notification::assertNothingSent();
    }

    public function test_mail_is_skipped_if_the_recipient_graduates_between_claim_and_send(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $thread = QaThread::factory()->create();
        DB::listen(static function (QueryExecuted $query) use ($thread): void {
            if (str_starts_with($query->sql, 'insert into `notification_mail_claims`')) {
                User::query()->whereKey($thread->user_id)->update(['status' => UserStatus::Graduated->value]);
            }
        });

        $reply = app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => 'テスト']);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());
        $this->assertDatabaseHas('notifications', ['source_id' => $reply->id]);
        $this->assertDatabaseMissing('notification_mail_claims', ['source_id' => $reply->id]);
        Notification::assertNothingSent();
    }

    public function test_mail_channel_failure_leaves_in_app_notification_and_claim(): void
    {
        Notification::shouldReceive('sendNow')->once()->andThrow(new RuntimeException('Simulated mail failure'));
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $thread = QaThread::factory()->create();
        $reply = app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => 'テスト']);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());
        $this->assertDatabaseHas('notifications', ['source_id' => $reply->id]);
        $this->assertDatabaseHas('notification_mail_claims', ['source_id' => $reply->id, 'status' => 'unknown']);
    }
}
