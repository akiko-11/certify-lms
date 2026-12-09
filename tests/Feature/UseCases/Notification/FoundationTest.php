<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Notification;

use App\Models\QaReply;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_schema_is_available(): void
    {
        $this->assertTrue(Schema::hasColumns('notifications', ['notifiable_id', 'source_id', 'qa_reply_id', 'read_at']));
        $this->assertTrue(Schema::hasColumns('notification_mail_claims', ['notifiable_id', 'source_id', 'created_at']));
    }

    public function test_standard_relationship_and_database_cascade_survive_rollback(): void
    {
        $user = User::factory()->student()->create();
        $reply = QaReply::factory()->create();
        $notification = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'qa_reply_received',
            'source_id' => $reply->id,
            'qa_reply_id' => $reply->id,
            'qa_thread_id' => $reply->qa_thread_id,
            'data' => ['title' => 'テスト'],
            'read_at' => now(),
        ]);

        $this->assertInstanceOf(DatabaseNotification::class, $user->readNotifications()->first());
        $this->assertSame(['title' => 'テスト'], $notification->fresh()->data);

        DB::beginTransaction();
        $reply->thread->delete();
        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);
        DB::rollBack();

        $this->assertDatabaseHas('notifications', ['id' => $notification->id]);
        $reply->delete();
        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);
    }

    public function test_database_enforces_event_uniqueness_per_recipient_and_mail_claim(): void
    {
        $user = User::factory()->coach()->create();
        $event = ['type' => 'meeting_reserved', 'source_id' => (string) Str::ulid()];
        $user->notifications()->create($event + ['id' => (string) Str::uuid(), 'data' => []]);
        try {
            $user->notifications()->create($event + ['id' => (string) Str::uuid(), 'data' => []]);
            $this->fail('The second in-app notification must be rejected.');
        } catch (UniqueConstraintViolationException) {
            $this->assertDatabaseCount('notifications', 1);
        }

        $claim = $event + ['notifiable_id' => $user->id, 'notifiable_type' => $user->getMorphClass(), 'created_at' => now()];
        DB::table('notification_mail_claims')->insert($claim);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('notification_mail_claims')->insert($claim);
    }
}
