<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Notification;

use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Models\NotificationDispatch;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\Services\NotificationDeliveryService;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\QaReply\StoreAction;
use App\UseCases\User\WithdrawAction;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\Support\ClearsNotificationFixtures;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;
use Throwable;

final class NotificationConcurrencyTest extends TestCase
{
    use ClearsNotificationFixtures, CreatesBusinessNotifications, DatabaseMigrations {
        ClearsNotificationFixtures::afterRefreshingDatabase insteadof DatabaseMigrations;
    }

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
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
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
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());
        $this->assertDatabaseHas('notifications', ['source_id' => $saved->id]);
        $this->assertDatabaseHas('notification_mail_claims', ['source_id' => $saved->id]);
        Notification::assertSentToTimes($thread->user, BusinessNotificationMail::class, 1);
    }

    public function test_m3_two_delivery_calls_contend_for_an_uncommitted_mail_claim(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        Log::spy();
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $delivery = app(NotificationDeliveryService::class);

        $this->withPeer(function (Connection $primary, Connection $peer) use ($delivery, $meeting, $student, $coach): void {
            $overlap = false;
            // The INSERT has run on the primary connection, but is not yet visible to the peer.
            DB::listen(function (QueryExecuted $query) use ($primary, $peer, $delivery, $meeting, $student, &$overlap): void {
                if ($query->connection !== $primary || $overlap || ! str_starts_with($query->sql, 'insert into `notification_mail_claims`')) {
                    return;
                }
                $overlap = true;
                $this->assertSame(1, $primary->transactionLevel());
                $this->assertSame(0, $peer->table('notification_mail_claims')->count());
                $this->onPeer(function () use ($delivery, $meeting, $student): void {
                    try {
                        $this->deliverReservation($delivery, $meeting, $student);
                        $this->fail('The recipient must still be locked.');
                    } catch (QueryException $failure) {
                        $this->assertEquals(1205, $failure->errorInfo[1]);
                    }
                });
                Notification::assertNothingSent();
                Log::shouldHaveReceived('warning')->withArgs(
                    fn (string $message, array $context) => $context['stage'] === 'mail_claim' && $context['exception'] === QueryException::class
                )->once();
            });

            $this->deliverReservation($delivery, $meeting, $student);
            $this->assertTrue($overlap);
            $this->onPeer(fn () => $this->deliverReservation($delivery, $meeting, $student));

            $this->assertDatabaseCount('notifications', 1);
            $this->assertDatabaseCount('notification_mail_claims', 1);
            Notification::assertSentToTimes($coach, BusinessNotificationMail::class, 1);
        });
    }

    public function test_m3_real_registration_and_read_all_block_each_other_in_both_directions(): void
    {
        Notification::fake();
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        Log::spy();
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $firstSlot = now()->addDay()->startOfHour();
        $before = Meeting::factory()->forStudent($student)->forCoach($coach)->create(['scheduled_at' => $firstSlot]);
        $after = Meeting::factory()->forStudent($student)->forCoach($coach)->create(['scheduled_at' => $firstSlot->copy()->addHour()]);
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

            $this->deliverReservation($delivery, $before, $student);
            $this->assertTrue($registrationReached);

            $primary->beforeExecuting(function (string $sql) use ($delivery, $student, $after, &$readAllReached): void {
                if ($readAllReached || ! str_starts_with($sql, 'update `notifications`')) {
                    return;
                }
                $readAllReached = true;
                $this->onPeer(function () use ($delivery, $after, $student): void {
                    try {
                        $this->deliverReservation($delivery, $after, $student);
                        $this->fail('The read-all transaction must still hold the recipient lock.');
                    } catch (QueryException $failure) {
                        $this->assertEquals(1205, $failure->errorInfo[1]);
                    }
                });
                $this->assertDatabaseMissing('notifications', ['source_id' => $after->id]);
                Log::shouldHaveReceived('warning')->withArgs(
                    fn (string $message, array $context) => $context['stage'] === 'database' && $context['exception'] === QueryException::class
                )->once();
            });

            $readAll($coach);
            $this->assertTrue($readAllReached);
            $first = $coach->notifications()->where('source_id', $before->id)->sole();
            $this->assertNotNull($first->read_at);

            // Re-invoke the same event after the lock is released to check the committed ordering.
            $this->onPeer(fn () => $this->deliverReservation($delivery, $after, $student));
            $late = $coach->notifications()->where('source_id', $after->id)->sole();
            $this->assertNull($late->read_at);
            $this->travel(1)->minute();
            $readAll($coach);
            $this->assertEquals($first->read_at, $first->fresh()->read_at);
            $this->assertNotNull($late->fresh()->read_at);
            Notification::assertSentToTimes($coach, BusinessNotificationMail::class, 2);
        });
    }

    public function test_reminder_runs_contend_during_an_uncommitted_claim_and_never_send_twice(): void
    {
        $meeting = Meeting::factory()->create(['scheduled_at' => now()->addDay()->startOfDay()]);
        Log::spy();

        $this->withPeer(function (Connection $primary, Connection $peer) use ($meeting): void {
            $observation = [];
            $events = $primary->getEventDispatcher();
            $primary->setEventDispatcher(clone $events);
            try {
                $primary->listen(function (QueryExecuted $query) use ($meeting, $primary, $peer, &$observation): void {
                    if ($query->connection !== $primary || $observation !== [] || ! str_starts_with($query->sql, 'insert into `notification_mail_claims`')) {
                        return;
                    }
                    $observation['primary_level'] = $primary->transactionLevel();
                    try {
                        $observation['db'] = $peer->selectOne('select database() as db')->db;
                        $observation['claims_before'] = $peer->table('notification_mail_claims')->count();
                        try {
                            $peer->transaction(fn () => $peer->table('users')->where('id', $meeting->student_id)->lockForUpdate()->first());
                        } catch (QueryException $failure) {
                            $observation['driver_code'] = $failure->errorInfo[1] ?? null;
                        }
                        $this->onPeer(fn () => $this->deliverReminder($meeting));
                        $observation['in_app_during'] = $peer->table('notifications')->where('notifiable_id', $meeting->student_id)->count();
                        $observation['claims_during'] = $peer->table('notification_mail_claims')->where('notifiable_id', $meeting->student_id)->count();
                        $observation['mail_during'] = Mail::getSymfonyTransport()->messages()->filter(
                            fn ($sent) => $sent->getOriginalMessage()->getTo()[0]->getAddress() === $meeting->student->email
                        )->count();
                        $observation['completed'] = true;
                    } catch (Throwable $failure) {
                        $observation['unexpected'] = $failure;
                    }
                });

                $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])->assertSuccessful();
                $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));
            } finally {
                $primary->setEventDispatcher($events);
            }
            $this->assertArrayNotHasKey('unexpected', $observation);
            $this->assertTrue($observation['completed'] ?? false);
            $this->assertSame('testing', $observation['db']);
            $this->assertSame(1, $observation['primary_level']);
            $this->assertSame(1205, (int) ($observation['driver_code'] ?? 0));
            $this->assertSame(0, $observation['claims_before']);
            $this->assertSame(1, $observation['in_app_during']);
            $this->assertSame(0, $observation['claims_during']);
            $this->assertSame(0, $observation['mail_during']);
            Log::shouldHaveReceived('warning')->withArgs(
                fn (string $message, array $context) => $context['stage'] === 'mail_claim'
                    && $context['source_id'] === $meeting->id
                    && $context['recipient_id'] === $meeting->student_id
                    && $context['exception'] === QueryException::class
            )->once();
            $this->assertDatabaseCount('notifications', 2);
            $this->assertDatabaseCount('notification_mail_claims', 2);
            $this->assertCount(2, Mail::getSymfonyTransport()->messages());

            $this->onPeer(fn () => $this->deliverReminder($meeting));

            $this->assertDatabaseCount('notifications', 2);
            $this->assertDatabaseCount('notification_mail_claims', 2);
            $this->assertCount(2, Mail::getSymfonyTransport()->messages());
        });
    }

    public function test_read_all_completes_while_reminder_holds_the_meeting_before_locking_recipient(): void
    {
        $meeting = Meeting::factory()->create(['scheduled_at' => now()->addDay()->startOfDay()]);
        $student = $meeting->student;
        $previous = $this->notice($student, 'meeting_reserved', $meeting->id);

        $this->withPeer(function (Connection $primary, Connection $peer) use ($meeting, $student, $previous): void {
            $observation = [];
            $primary->beforeExecuting(function (string $sql, array $bindings) use ($primary, $peer, $student, $previous, &$observation): void {
                if ($observation !== [] || ! str_contains($sql, 'from `users`') || ! str_ends_with($sql, 'for update')
                    || ! in_array($student->id, $bindings, true)) {
                    return;
                }

                $observation['level'] = $primary->transactionLevel();
                $observation['db'] = $peer->selectOne('select database() as db')->db;
                try {
                    $this->onPeer(fn () => app(MarkAllAsReadAction::class)($student));
                    $observation['read_at'] = $peer->table('notifications')->where('id', $previous->id)->value('read_at');
                } catch (Throwable $failure) {
                    $observation['failure'] = $failure;
                }
                $observation['completed'] = true;
            });

            $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])->assertSuccessful();
            $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));

            $this->assertTrue($observation['completed'] ?? false);
            $this->assertSame('testing', $observation['db']);
            $this->assertSame(1, $observation['level']);
            $driverCode = ($observation['failure'] ?? null) instanceof QueryException
                ? $observation['failure']->errorInfo[1]
                : null;
            $this->assertArrayNotHasKey('failure', $observation, 'Read-all must complete while the reminder holds the meeting, driver code '.($driverCode ?? 'none'));
            $this->assertNotNull($observation['read_at']);
            $this->assertNotNull($previous->fresh()->read_at);
            $this->assertNull($student->notifications()->where('type', 'meeting_reminder_eve')->sole()->read_at);
            $this->assertSame(2, DB::table('notification_mail_claims')->where('source_id', $meeting->id)->count());
        });
    }

    public function test_reminder_waits_for_recipient_while_read_all_holds_compatible_meeting_lock(): void
    {
        $meeting = Meeting::factory()->create(['scheduled_at' => now()->addDay()->startOfDay()]);
        $student = $meeting->student;
        $previous = $this->notice($student, 'meeting_reserved', $meeting->id);
        Log::spy();

        $this->withPeer(function (Connection $primary, Connection $peer) use ($meeting, $student, $previous): void {
            $readAll = app(MarkAllAsReadAction::class);
            $observation = [];
            $lockedRecipientQueryReached = false;
            $peer->beforeExecuting(static function (string $sql, array $bindings) use ($student, &$lockedRecipientQueryReached): void {
                if (str_contains($sql, 'from `users`') && str_ends_with($sql, 'for update') && in_array($student->id, $bindings, true)) {
                    $lockedRecipientQueryReached = true;
                }
            });

            $events = $primary->getEventDispatcher();
            $primary->setEventDispatcher(clone $events);
            try {
                $primary->listen(function (QueryExecuted $query) use ($primary, $peer, $meeting, &$observation): void {
                    if ($query->connection !== $primary || $observation !== [] || ! str_starts_with($query->sql, 'update `notifications`')) {
                        return;
                    }

                    $observation['level'] = $primary->transactionLevel();
                    try {
                        $this->onPeer(fn () => $this->deliverReminder($meeting));
                        $observation['student_notices'] = $peer->table('notifications')->where('notifiable_id', $meeting->student_id)->count();
                        $observation['coach_claims'] = $peer->table('notification_mail_claims')->where('notifiable_id', $meeting->coach_id)->count();
                        $observation['completed'] = true;
                    } catch (Throwable $failure) {
                        $observation['exception'] = $failure;
                    }
                });
                $readAll($student);
            } finally {
                $primary->setEventDispatcher($events);
            }

            $this->assertArrayNotHasKey('exception', $observation);
            $this->assertTrue($observation['completed'] ?? false);
            $this->assertSame(1, $observation['level']);
            $this->assertTrue($lockedRecipientQueryReached, 'The peer must reach the recipient lock while read-all holds the meeting lock.');
            $this->assertSame(1, $observation['student_notices']);
            $this->assertSame(1, $observation['coach_claims']);
            $this->assertNotNull($previous->fresh()->read_at);
            $this->assertCount(1, Mail::getSymfonyTransport()->messages());

            $this->onPeer(fn () => $this->deliverReminder($meeting));
            $this->assertNull($student->notifications()->where('type', 'meeting_reminder_eve')->sole()->read_at);
            $this->assertDatabaseCount('notifications', 3);
            $this->assertDatabaseCount('notification_mail_claims', 2);
            $this->assertCount(2, Mail::getSymfonyTransport()->messages());
        });
    }

    #[DataProvider('concurrentMeetingChanges')]
    public function test_reminder_respects_an_uncommitted_then_committed_meeting_change(string $change): void
    {
        $meeting = Meeting::factory()->create(['scheduled_at' => now()->addDay()->startOfDay()]);
        $student = $meeting->student;

        $this->withPeer(function (Connection $primary, Connection $peer) use ($change, $meeting, $student): void {
            $primary->beginTransaction();
            try {
                if ($change === 'cancel') {
                    $this->actingAs($student)->post(route('meetings.cancel', $meeting))->assertRedirect(route('meetings.show', $meeting));
                } else {
                    app(WithdrawAction::class)($student, User::factory()->admin()->create());
                }

                $this->assertSame(1, $primary->transactionLevel());
                $this->assertSame('testing', $peer->selectOne('select database() as db')->db);
                $this->onPeer(fn () => $this->deliverReminder($meeting));
                $this->assertDatabaseMissing('notification_mail_claims', ['source_id' => $meeting->id, 'notifiable_id' => $student->id]);
                $this->assertCount($change === 'cancel' ? 0 : 1, Mail::getSymfonyTransport()->messages());
                $primary->commit();
            } finally {
                if ($primary->transactionLevel() > 0) {
                    $primary->rollBack(0);
                }
            }

            $this->onPeer(fn () => $this->deliverReminder($meeting));
            $reminders = $peer->table('notifications')->where('source_id', $meeting->id)->where('type', 'meeting_reminder_eve');
            $this->assertSame(0, (clone $reminders)->where('notifiable_id', $student->id)->count());
            $this->assertSame($change === 'cancel' ? 0 : 1, $reminders->count());
            $this->assertCount($change === 'cancel' ? 0 : 1, Mail::getSymfonyTransport()->messages());
        });
    }

    public static function concurrentMeetingChanges(): array
    {
        return [['cancel'], ['withdraw']];
    }

    private function deliverReservation(NotificationDeliveryService $delivery, Meeting $meeting, User $actor): void
    {
        $request = new NotificationDispatch([
            'type' => NotificationType::MeetingReserved,
            'source_id' => $meeting->id,
            'context' => ['actor_name' => $actor->name],
        ]);
        $delivery->deliver($request, $meeting->coach_id, (string) Str::uuid());
    }

    private function deliverReminder(Meeting $meeting): void
    {
        $request = new NotificationDispatch([
            'type' => NotificationType::MeetingReminderEve,
            'source_id' => $meeting->id,
            'context' => [
                'scheduled_at' => $meeting->scheduled_at->toDateTimeString(),
                'enrollment_id' => $meeting->enrollment_id,
                'certification_name' => $meeting->enrollment->certification->name,
            ],
        ]);
        foreach ([$meeting->student_id, $meeting->coach_id] as $recipientId) {
            try {
                app(NotificationDeliveryService::class)->deliver($request, $recipientId, (string) Str::uuid());
            } catch (QueryException $failure) {
                $this->assertEquals(1205, $failure->errorInfo[1]);
            }
        }
    }

    private function withPeer(callable $test): void
    {
        $primary = DB::connection();
        $key = 'database.connections.notification_peer';
        $previous = config($key);
        config([$key => $primary->getConfig()]);
        $peer = DB::connection('notification_peer');
        $peer->statement('set session innodb_lock_wait_timeout = 1');

        try {
            $test($primary, $peer);
        } finally {
            $primary->rollBack(0);
            $peer->rollBack(0);
            DB::purge('notification_peer');
            config([$key => $previous]);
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
