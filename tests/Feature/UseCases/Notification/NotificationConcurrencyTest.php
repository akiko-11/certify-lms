<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Notification;

use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\Services\NotificationDeliveryService;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\QaReply\StoreAction;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

final class NotificationConcurrencyTest extends TestCase
{
    use CreatesBusinessNotifications, DatabaseMigrations;

    public function test_read_all_serializes_with_recipient_lock_and_respects_commit_order(): void
    {
        $user = User::factory()->student()->create();
        $meeting = Meeting::factory()->forStudent($user)->create();
        $after = Meeting::factory()->forStudent($user)->create();
        config(['database.connections.notification_peer' => DB::connection()->getConfig()]);
        $peer = DB::connection('notification_peer');
        $primary = DB::connection();
        $timeout = (int) $primary->selectOne('select @@session.innodb_lock_wait_timeout as timeout')->timeout;
        $primary->statement('set session innodb_lock_wait_timeout = 1');

        try {
            $peer->beginTransaction();
            $peer->table('users')->where('id', $user->id)->lockForUpdate()->first();
            $id = (string) Str::uuid();
            $peer->table('notifications')->insert([
                'id' => $id, 'notifiable_id' => $user->id, 'notifiable_type' => $user->getMorphClass(),
                'type' => 'meeting_reserved', 'source_id' => $meeting->id, 'data' => '{}',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->assertDatabaseMissing('notifications', ['id' => $id]);

            try {
                app(MarkAllAsReadAction::class)($user);
                $this->fail('Read-all must wait for the recipient lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, $exception->errorInfo[1]);
            }
            $peer->commit();

            app(MarkAllAsReadAction::class)($user);
            $before = $user->notifications()->findOrFail($id);
            $this->assertNotNull($before->read_at);
            $late = $this->notice($user, 'meeting_reserved', $after->id);
            $this->assertNull($late->fresh()->read_at);

            $this->travel(1)->minute();
            app(MarkAllAsReadAction::class)($user);
            $this->assertEquals($before->read_at, $before->fresh()->read_at);
            $this->assertNotNull($late->fresh()->read_at);
        } finally {
            $peer->rollBack(0);
            DB::purge('notification_peer');
            $primary->statement('set session innodb_lock_wait_timeout = '.$timeout);
        }
    }

    public function test_real_outer_commit_sends_and_real_rollback_does_not(): void
    {
        Notification::fake();
        $thread = QaThread::factory()->create();
        $answerer = User::factory()->student()->create();
        $action = app(StoreAction::class);

        DB::beginTransaction();
        $discarded = $action($thread, $answerer, ['body' => 'ロールバック']);
        $this->assertDatabaseCount('notifications', 0);
        DB::rollBack();
        $this->assertModelMissing($discarded);
        Notification::assertNothingSent();

        DB::beginTransaction();
        $saved = $action($thread, $answerer, ['body' => 'コミット']);
        Notification::assertNothingSent();
        DB::commit();
        $this->assertDatabaseHas('notifications', ['source_id' => $saved->id]);
        $this->assertDatabaseHas('notification_mail_claims', ['source_id' => $saved->id]);
        Notification::assertSentToTimes($thread->user, BusinessNotificationMail::class, 1);
    }

    public function test_m3_two_delivery_calls_contend_for_an_uncommitted_mail_claim(): void
    {
        Notification::fake();
        Log::spy();
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $delivery = app(NotificationDeliveryService::class);

        $this->withPeer(function (Connection $primary, Connection $peer) use ($delivery, $meeting, $student, $coach): void {
            $overlap = false;
            $primary->beforeExecuting(static function (string $sql) use ($primary, &$overlap): void {
                if (! $overlap && str_starts_with($sql, 'insert into `notification_mail_claims`')) {
                    $primary->beginTransaction();
                }
            });

            // The INSERT has run on the primary connection, but is not yet visible to the peer.
            DB::listen(function (QueryExecuted $query) use ($primary, $peer, $delivery, $meeting, $student, &$overlap): void {
                if ($query->connection !== $primary || $overlap || ! str_starts_with($query->sql, 'insert into `notification_mail_claims`')) {
                    return;
                }
                $overlap = true;
                $this->assertSame(1, $primary->transactionLevel());
                $this->assertSame(0, $peer->table('notification_mail_claims')->count());
                $this->onPeer(fn () => $delivery->deliver(NotificationType::MeetingReserved, $meeting->id, $student->id));
                Notification::assertNothingSent();
                Log::shouldHaveReceived('warning')->once()->withArgs(
                    fn (string $message, array $context) => $context['stage'] === 'mail_claim' && $context['exception'] === QueryException::class
                );
                $primary->commit();
            });

            $delivery->deliver(NotificationType::MeetingReserved, $meeting->id, $student->id);
            $this->assertTrue($overlap);
            $this->onPeer(fn () => $delivery->deliver(NotificationType::MeetingReserved, $meeting->id, $student->id));

            $this->assertDatabaseCount('notifications', 1);
            $this->assertDatabaseCount('notification_mail_claims', 1);
            Notification::assertSentToTimes($coach, BusinessNotificationMail::class, 1);
        });
    }

    public function test_m3_real_registration_and_read_all_block_each_other_in_both_directions(): void
    {
        Notification::fake();
        Log::spy();
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $before = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $after = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $delivery = app(NotificationDeliveryService::class);
        $readAll = app(MarkAllAsReadAction::class);

        $this->withPeer(function (Connection $primary) use ($delivery, $readAll, $coach, $student, $before, $after): void {
            $registrationReached = false;
            $readAllReached = false;
            $primary->beforeExecuting(function (string $sql) use ($readAll, $coach, &$registrationReached): void {
                if ($registrationReached || ! str_starts_with($sql, 'insert into `notifications`')) {
                    return;
                }
                $registrationReached = true;

                $this->onPeer(function () use ($readAll, $coach): void {
                    try {
                        $readAll($coach);
                        $this->fail('Read-all must wait while registration holds the recipient row.');
                    } catch (QueryException $exception) {
                        $this->assertSame(1205, $exception->errorInfo[1]);
                    }
                });
            });

            $delivery->deliver(NotificationType::MeetingReserved, $before->id, $student->id);
            $this->assertTrue($registrationReached);

            $primary->beforeExecuting(function (string $sql) use ($delivery, $student, $after, &$readAllReached): void {
                if ($readAllReached || ! str_starts_with($sql, 'update `notifications`')) {
                    return;
                }
                $readAllReached = true;
                $this->onPeer(fn () => $delivery->deliver(NotificationType::MeetingReserved, $after->id, $student->id));
                $this->assertDatabaseMissing('notifications', ['source_id' => $after->id]);
                Log::shouldHaveReceived('warning')->once()->withArgs(
                    fn (string $message, array $context) => $context['stage'] === 'database' && $context['exception'] === QueryException::class
                );
            });

            $readAll($coach);
            $this->assertTrue($readAllReached);
            $first = $coach->notifications()->where('source_id', $before->id)->sole();
            $this->assertNotNull($first->read_at);

            // Re-invoke the same event after the lock is released to check the committed ordering.
            $this->onPeer(fn () => $delivery->deliver(NotificationType::MeetingReserved, $after->id, $student->id));
            $late = $coach->notifications()->where('source_id', $after->id)->sole();
            $this->assertNull($late->read_at);
            $this->travel(1)->minute();
            $readAll($coach);
            $this->assertEquals($first->read_at, $first->fresh()->read_at);
            $this->assertNotNull($late->fresh()->read_at);
            Notification::assertSentToTimes($coach, BusinessNotificationMail::class, 2);
        });
    }

    private function withPeer(callable $test): void
    {
        $primary = DB::connection();
        config(['database.connections.notification_peer' => $primary->getConfig()]);
        $peer = DB::connection('notification_peer');
        $peer->statement('set session innodb_lock_wait_timeout = 1');

        try {
            $test($primary, $peer);
        } finally {
            $primary->rollBack(0);
            $peer->rollBack(0);
            DB::purge('notification_peer');
        }
    }

    private function onPeer(callable $action): void
    {
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('notification_peer');

        try {
            $action();
        } finally {
            DB::setDefaultConnection($original);
        }
    }
}
