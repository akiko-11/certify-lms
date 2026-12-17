<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Events\ChatMessageSent;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\UseCases\Chat\StoreMessageAction;
use App\View\Composers\NotificationBadgeComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

final class NotificationFailureIsolationTest extends TestCase
{
    use CreatesBusinessNotifications, RefreshDatabase;

    public function test_h1_existing_details_render_without_a_badge_when_only_the_counter_fails(): void
    {
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->forStudent($student)->create(['topic' => '面談の本文']);
        $this->notice($student, 'meeting_reserved', $meeting->id);
        $room = ChatRoom::factory()->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);
        ChatMessage::factory()->create(['chat_room_id' => $room->id, 'body' => 'チャットの本文']);
        $question = QaThread::factory()->create(['title' => '質問のタイトル']);

        $this->actingAs($student)->get(route('qa-board.show', $question))
            ->assertOk()->assertSee('aria-label="通知 (1 件未読)"', false);

        $this->breakUnreadCount();
        foreach ([
            [route('chat.show', $room), 'チャットの本文'],
            [route('meetings.show', $meeting), '面談の本文'],
            [route('qa-board.show', $question), '質問のタイトル'],
        ] as [$url, $body]) {
            $this->get($url)->assertOk()->assertSee($body)->assertSee('aria-label="通知"', false)
                ->assertDontSee('aria-label="通知 (', false);
        }

        $view = view('layouts._partials.topbar');
        app(NotificationBadgeComposer::class)->compose($view);
        $this->assertNull($view->getData()['notificationBadge']);
    }

    public function test_h1_inbox_database_failure_is_not_rendered_as_an_empty_inbox(): void
    {
        $student = User::factory()->student()->create();
        $this->breakUnreadCount();

        $this->actingAs($student)->get('/notifications')->assertStatus(500)->assertDontSee('通知はありません');
    }

    public function test_h2_log_failure_does_not_block_the_mail_channel_or_other_recipients(): void
    {
        $this->withoutExceptionHandling();
        Notification::fake();
        [$student, $room, $first, $other] = $this->chatWithTwoCoaches();
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($first): void {
            if (str_starts_with($sql, 'insert into `notifications`') && in_array($first->id, $bindings, true)) {
                throw new RuntimeException('notification insert failed');
            }
        });
        Log::partialMock()->shouldReceive('warning')->once()->andThrow(new RuntimeException('log unavailable'));

        $this->actingAs($student)->post(route('chat.storeMessage', $room), ['body' => '送信したメッセージ'])
            ->assertRedirect(route('chat.show', $room))->assertSessionHas('success');

        $this->assertDatabaseHas('chat_messages', ['chat_room_id' => $room->id, 'body' => '送信したメッセージ']);
        $this->assertDatabaseCount('notifications', 0);
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain(), 'DeliverNotificationJob', RuntimeException::class
        );
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $first->id]);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $other->id]);
        Notification::assertSentToTimes($first, BusinessNotificationMail::class, 1);
        Notification::assertSentToTimes($other, BusinessNotificationMail::class, 1);
    }

    public function test_h2_read_sync_and_log_failure_do_not_break_meeting_detail(): void
    {
        $this->withoutExceptionHandling();
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->forStudent($student)->create(['topic' => '表示される面談の本文']);
        $notice = $this->notice($student, 'meeting_reserved', $meeting->id);
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'update `notifications`')) {
                throw new RuntimeException('read update failed');
            }
        });
        Log::partialMock()->shouldReceive('warning')->once()->andThrow(new RuntimeException('log unavailable'));

        $this->actingAs($student)->get(route('meetings.show', $meeting))->assertOk()->assertSee('表示される面談の本文');
        $this->assertNull($notice->fresh()->read_at);
    }

    public function test_h2_log_failure_does_not_replace_the_original_broadcast_exception(): void
    {
        Notification::fake();
        [$student, $room] = $this->chatWithTwoCoaches();
        $broadcast = new RuntimeException('original broadcast failure');
        Event::listen(ChatMessageSent::class, static function () use ($broadcast): never {
            throw $broadcast;
        });
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'insert into `jobs`')) {
                throw new RuntimeException('notification enqueue failed');
            }
        });
        Log::partialMock()->shouldReceive('warning')->andThrow(new RuntimeException('log unavailable'));

        try {
            app(StoreMessageAction::class)($student, $room, ['body' => 'Broadcast確認']);
            $this->fail('Broadcast exception must propagate.');
        } catch (RuntimeException $actual) {
            $this->assertSame($broadcast, $actual);
        }
        $this->assertDatabaseHas('notification_dispatches', ['enqueued_at' => null]);
        $this->assertDatabaseHas('chat_messages', ['chat_room_id' => $room->id, 'body' => 'Broadcast確認']);
    }

    private function breakUnreadCount(): void
    {
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'select count(*) as aggregate from `notifications`') && str_contains($sql, '`read_at` is null')) {
                throw new RuntimeException('unread counter unavailable');
            }
        });
    }

    private function chatWithTwoCoaches(): array
    {
        $student = User::factory()->student()->create();
        $first = User::factory()->coach()->create();
        $other = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($first->id, ['assigned_by_user_id' => $admin->id, 'assigned_at' => now()]);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        foreach ([$student, $first, $other] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }

        return [$student, $room, $first, $other];
    }
}
