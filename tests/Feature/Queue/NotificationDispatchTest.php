<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Jobs\DeliverNotificationJob;
use App\Jobs\DispatchAnnouncementJob;
use App\Jobs\ExpandChatNotificationJob;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\NotificationDispatch;
use App\Models\QaThread;
use App\Models\User;
use App\Services\AnnouncementSubmissionToken;
use App\UseCases\Chat\StoreMessageAction;
use App\UseCases\QaReply\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class NotificationDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_reply_persists_before_any_notification_is_delivered(): void
    {
        Queue::fake();
        $thread = QaThread::factory()->create();
        $answerer = User::factory()->student()->create();

        $reply = app(StoreAction::class)($thread, $answerer, ['body' => '回答']);

        $this->assertModelExists($reply);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushedOn('notifications', DeliverNotificationJob::class, function (DeliverNotificationJob $job) use ($reply, $thread): bool {
            return $job->connection === 'database' && $job->recipientId === $thread->user_id
                && NotificationDispatch::query()->findOrFail($job->dispatchId)->source_id === $reply->id;
        });
    }

    public function test_chat_posts_to_one_expansion_job_and_preserves_broadcast_configuration(): void
    {
        Queue::fake([ExpandChatNotificationJob::class]);
        $room = ChatRoom::factory()->create();
        $sender = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach->id]);
        $message = app(StoreMessageAction::class)($sender, $room, ['body' => '相談']);

        Queue::assertPushedOn('notifications', ExpandChatNotificationJob::class, function (ExpandChatNotificationJob $job) use ($message, $coach): bool {
            $request = NotificationDispatch::query()->findOrFail($job->dispatchId);

            return $job->connection === 'database' && $request->source_id === $message->id
                && $request->context['recipient_ids'] === [$coach->id];
        });
        $this->assertSame('sync', config('queue.default'));
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_reservation_and_cancellation_enqueue_separate_events_for_the_opposite_participant(): void
    {
        Queue::fake();
        $at = now()->addDay()->setTime(10, 0);
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, ['assigned_by_user_id' => $admin->id, 'assigned_at' => now()]);
        $enrollment = Enrollment::factory()->learning()->for($student, 'user')->for($certification)->create();
        CoachAvailability::factory()->forCoach($coach)->onDay($at->dayOfWeek)->timeRange('09:00:00', '18:00:00')->create();

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $at->format('Y-m-d\TH:i:s'), 'topic' => '相談',
        ])->assertSessionHas('success');
        $meeting = Meeting::query()->sole();
        $this->actingAs($coach)->post(route('meetings.cancel', $meeting))->assertSessionHas('success');

        foreach (['meeting_reserved' => $coach->id, 'meeting_canceled' => $student->id] as $type => $recipientId) {
            Queue::assertPushedOn('notifications', DeliverNotificationJob::class, function (DeliverNotificationJob $job) use ($type, $recipientId, $meeting): bool {
                $request = NotificationDispatch::query()->findOrFail($job->dispatchId);

                return $job->connection === 'database' && $job->recipientId === $recipientId
                    && $request->source_id === $meeting->id && $request->type->value === $type;
            });
        }
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushed(DeliverNotificationJob::class, 2);
    }

    public function test_announcement_post_only_accepts_and_enqueues_one_parent(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        User::factory()->student()->count(10)->create();

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => 'お知らせ',
            'body' => '本文',
            'target_type' => 'all_students',
            'submission_token' => AnnouncementSubmissionToken::issue($admin),
        ])->assertSessionHas('success', 'お知らせの配信を受け付けました。');

        $this->assertNull(Announcement::query()->sole()->dispatched_at);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushedOn('announcement-fanout', DispatchAnnouncementJob::class, fn (DispatchAnnouncementJob $job): bool => $job->connection === 'database');
        Queue::assertCount(1);
    }

    public function test_announcement_post_has_constant_query_count_with_many_recipients(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        User::factory()->student()->create();
        $submit = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->actingAs($admin)->post(route('admin.announcements.store'), [
                    'title' => 'お知らせ',
                    'body' => '本文',
                    'target_type' => 'all_students',
                    'submission_token' => AnnouncementSubmissionToken::issue($admin),
                ])->assertSessionHas('success');

                return count(array_filter(DB::getQueryLog(), static fn (array $entry): bool => str_contains(
                    $entry['query'], 'announcements'
                ) || str_contains($entry['query'], 'notification_dispatches') || str_contains($entry['query'], 'users')));
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };

        $small = $submit();
        User::factory()->student()->count(500)->create();
        $this->assertSame($small, $submit());
        Queue::assertPushed(DispatchAnnouncementJob::class, 2);
        $this->assertDatabaseCount('notifications', 0);
    }
}
