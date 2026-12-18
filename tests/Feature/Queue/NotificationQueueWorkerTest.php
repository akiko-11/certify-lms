<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Enums\NotificationType;
use App\Jobs\DeliverNotificationJob;
use App\Models\Announcement;
use App\Models\QaThread;
use App\Models\User;
use App\Services\NotificationReadService;
use App\Services\NotificationRollbackGuard;
use App\UseCases\QaReply\StoreAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\ClearsNotificationFixtures;
use Tests\TestCase;

final class NotificationQueueWorkerTest extends TestCase
{
    use ClearsNotificationFixtures, DatabaseMigrations {
        ClearsNotificationFixtures::afterRefreshingDatabase insteadof DatabaseMigrations;
    }

    public function test_real_commit_and_rollback_control_when_a_worker_can_deliver(): void
    {
        config(['database.connections.queue_observer' => DB::connection()->getConfig()]);
        $observer = DB::connection('queue_observer');
        $thread = QaThread::factory()->create();
        $actor = User::factory()->student()->create();
        $action = app(StoreAction::class);

        try {
            DB::beginTransaction();
            $discarded = $action($thread, $actor, ['body' => '取り消し']);
            $this->assertSame(0, $observer->table('jobs')->count());
            $this->runWorker();
            $this->assertSame(0, $observer->table('notifications')->count());
            DB::rollBack();
            $this->assertModelMissing($discarded);
            $this->assertDatabaseCount('notification_dispatches', 0);
            $this->assertDatabaseCount('jobs', 0);

            DB::beginTransaction();
            $saved = $action($thread, $actor, ['body' => '確定']);
            $this->assertSame(0, $observer->table('jobs')->count());
            DB::commit();
            $this->assertSame(1, $observer->table('jobs')->count());
            $this->assertSame(0, $observer->table('notifications')->count());
            $this->runWorker();

            $this->assertDatabaseHas('notifications', ['source_id' => $saved->id, 'notifiable_id' => $thread->user_id]);
            $this->assertDatabaseHas('notification_mail_claims', ['source_id' => $saved->id, 'status' => 'sent']);
        } finally {
            DB::rollBack(0);
            DB::purge('queue_observer');
        }
    }

    public function test_post_commit_enqueue_failure_can_be_recovered_and_processed_by_a_worker(): void
    {
        $rejectPush = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$rejectPush): void {
            if ($rejectPush && str_starts_with($sql, 'insert into `jobs`')) {
                throw new \RuntimeException('Test queue unavailable after commit');
            }
        });
        $this->reply();
        $this->assertDatabaseCount('qa_replies', 1);
        $this->assertDatabaseHas('notification_dispatches', ['enqueued_at' => null]);
        $this->assertDatabaseCount('jobs', 0);

        $rejectPush = false;
        $this->artisan('notifications:enqueue-pending')->assertSuccessful();
        $this->runWorker();
        $this->assertDatabaseHas('notification_mail_claims', ['status' => 'sent']);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_worker_backoff_failure_and_retry_preserve_the_in_app_notification(): void
    {
        $this->reply();
        foreach ([10, 30, 60] as $index => $delay) {
            $this->runWorker(mode: 'prepare-failure');
            $job = DB::table('jobs')->sole();
            $this->assertSame($index + 1, $job->attempts);
            $this->assertGreaterThanOrEqual($delay - 3, $job->available_at - time());
            $this->assertLessThanOrEqual($delay, $job->available_at - time());
            $this->assertDatabaseHas('notification_mail_claims', ['status' => 'retryable']);
            $this->assertDatabaseCount('failed_jobs', 0);
            $this->makeAvailable();
        }

        $this->runWorker(mode: 'prepare-failure');
        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('failed before transport', $failed->exception);
        $this->assertSame('notifications', $failed->queue);
        $this->assertSame('database', $failed->connection);
        $notice = DB::table('notifications')->sole()->id;
        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $this->runWorker();

        $this->assertSame($notice, DB::table('notifications')->sole()->id);
        $this->assertDatabaseHas('notification_mail_claims', ['status' => 'sent']);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_smtp_handoff_failure_is_durable_and_manual_retry_does_not_resend(): void
    {
        $this->reply();
        $first = $this->runWorker(mode: 'unknown');
        $this->assertStringContainsString('TEST_MAIL_ACCEPTED', $first->getOutput());
        $this->assertDatabaseHas('notification_mail_claims', ['status' => 'unknown']);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('delivery is unknown', $failed->exception);
        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();

        $retry = $this->runWorker(mode: 'observe');
        $this->assertStringNotContainsString('TEST_MAIL_ACCEPTED', $retry->getOutput());
        $this->assertDatabaseHas('notification_mail_claims', ['status' => 'unknown']);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_success_record_write_failure_leaves_durable_unknown_without_resend(): void
    {
        $this->reply();
        $worker = $this->runWorker(mode: 'receipt-write-failure');
        $this->assertStringContainsString('TEST_MAIL_ACCEPTED', $worker->getOutput());
        $this->assertDatabaseHas('notification_mail_claims', ['status' => 'unknown']);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('delivery is unknown', $failed->exception);

        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $retry = $this->runWorker(mode: 'observe');
        $this->assertStringNotContainsString('TEST_MAIL_ACCEPTED', $retry->getOutput());
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concurrent_worker_cannot_take_live_claim_and_crashed_worker_is_recovered(bool $finalAttempt): void
    {
        $thread = $this->reply();
        $dispatch = DB::table('notification_dispatches')->sole();
        if ($finalAttempt) {
            DB::table('jobs')->update(['attempts' => 3]);
        }
        $first = $this->worker(mode: 'pause-mail');
        $first->start();
        try {
            $this->waitForMarker($first, 'TEST_MAIL_ACCEPTED');
            $this->assertDatabaseHas('notification_mail_claims', ['status' => 'sending']);
            Bus::dispatch(new DeliverNotificationJob($dispatch->id, $thread->user_id, NotificationType::QaReply));
            $other = $this->runWorker(mode: 'observe');
            $this->assertStringNotContainsString('TEST_MAIL_ACCEPTED', $other->getOutput());
            $this->assertDatabaseHas('notification_mail_claims', ['status' => 'sending']);
            $this->assertDatabaseCount('notifications', 1);
        } finally {
            if ($first->isRunning()) {
                $first->signal(9);
                $first->stop(0, 9);
            }
        }

        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotNull(DB::table('jobs')->sole()->reserved_at);
        $this->expireReservation();
        DB::table('notification_mail_claims')->update(['lease_expires_at' => now()->subSecond()]);
        $recovered = $this->runWorker(mode: 'observe');
        $this->assertStringNotContainsString('TEST_MAIL_ACCEPTED', $recovered->getOutput());
        $this->assertDatabaseHas('notification_mail_claims', ['status' => 'unknown']);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('jobs', 0);
        if ($finalAttempt) {
            $this->artisan('queue:retry', ['id' => [DB::table('failed_jobs')->sole()->uuid]])->assertSuccessful();
            $this->assertStringNotContainsString('TEST_MAIL_ACCEPTED', $this->runWorker(mode: 'observe')->getOutput());
            $this->assertDatabaseHas('notification_mail_claims', ['status' => 'unknown']);
        }
    }

    public function test_notification_worker_waits_for_in_progress_view_then_preserves_read_time(): void
    {
        $thread = $this->reply();
        $request = DB::table('notification_dispatches')->sole();
        $worker = $this->worker(mode: 'observe-view-lock');

        DB::beginTransaction();
        try {
            $this->travel(-1)->minutes();
            app(NotificationReadService::class)->markDisplayed($thread->user, NotificationType::QaReply, [$request->source_id]);
            $readAt = DB::table('notification_views')->sole()->read_at;
            $this->travelBack();
            $worker->start();
            $this->waitForMarker($worker, 'TEST_RECIPIENT_LOCK');
            $this->assertDatabaseCount('notifications', 0);
            DB::commit();
            $worker->wait();

            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $notice = $thread->user->notifications()->sole();
            $this->assertSame($request->source_id, $notice->source_id);
            $this->assertSame($readAt, $notice->read_at->toDateTimeString());
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(0, 9);
            }
            DB::rollBack(0);
        }
    }

    public function test_parent_crash_after_child_insert_recovers_without_resending_or_reextracting(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->student()->count(2)->create();
        $announcement = QueuedAnnouncementTest::accept($admin);
        $parent = $this->worker('announcement-fanout', 'pause-fanout');
        $parent->start();
        try {
            $this->waitForMarker($parent, 'TEST_CHILD_INSERTED');
            $this->assertDatabaseCount('notifications', 2);
            $this->assertNull($announcement->fresh()->fanout_cursor);
            $this->assertDatabaseHas('jobs', ['queue' => 'announcement-mail']);
            $this->runWorker('announcement-mail');
        } finally {
            if ($parent->isRunning()) {
                $parent->signal(9);
                $parent->stop(0, 9);
            }
        }

        User::factory()->student()->create();
        $this->expireReservation();
        $this->runWorker('announcement-fanout');
        $this->runWorker('announcement-mail');
        $this->runWorker('announcement-mail');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('status', 'sent')->count());
        $this->assertNotNull($announcement->fresh()->fanout_completed_at);
    }

    public function test_new_migrations_down_and_up_preserve_existing_delivery_history(): void
    {
        $user = User::factory()->student()->create();
        $announcement = Announcement::factory()->create();
        $asRegistered = $announcement->dispatched_at;
        $notice = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => NotificationType::AdminAnnouncement->value,
            'source_id' => $announcement->id,
            'data' => ['title' => '旧通知'],
        ]);
        DB::table('notification_mail_claims')->insert([
            'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'type' => NotificationType::AdminAnnouncement->value, 'source_id' => $announcement->id, 'created_at' => now(),
        ]);

        $migrations = array_map(static fn (string $path) => require $path, glob(database_path('migrations/2026_12_16_00000[1-6]_*.php')));
        $this->assertCount(6, $migrations);
        $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $this->assertFalse(Schema::hasTable('jobs'));
        $this->assertFalse(Schema::hasTable('notification_dispatches'));
        $this->assertFalse(Schema::hasColumn('notification_mail_claims', 'status'));

        foreach ($migrations as $migration) {
            $migration->up();
        }
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('notification_dispatches'));
        $this->assertNull(DB::table('notification_mail_claims')->sole()->status);
        $this->assertModelExists($notice);
        $this->assertEquals($asRegistered, $announcement->fresh()->dispatched_at);
    }

    public function test_worker_failure_does_not_store_sql_bindings_or_exception_chain(): void
    {
        $this->reply();
        DB::table('jobs')->update(['attempts' => 3]);
        $worker = $this->runWorker(mode: 'private-sql');
        $this->assertStringContainsString('QueryException', $worker->getErrorOutput());
        $this->assertStringNotContainsString('TA05_PRIVATE_FIXTURE', $worker->getOutput().$worker->getErrorOutput());
        $exception = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('QueryException', $exception);
        $this->assertStringNotContainsString('TA05_PRIVATE_FIXTURE', $exception);
    }

    #[TestWith(['job'])]
    #[TestWith(['dispatch'])]
    #[TestWith(['announcement'])]
    #[TestWith(['claim'])]
    public function test_rollback_guard_keeps_schema_and_unresolved_records(string $kind): void
    {
        if ($kind === 'job' || $kind === 'dispatch' || $kind === 'claim') {
            $thread = $this->reply();
        }
        if ($kind === 'dispatch') {
            DB::table('jobs')->delete();
            DB::table('notification_dispatches')->update(['enqueued_at' => null]);
        }
        if ($kind === 'announcement') {
            Announcement::factory()->create(['dispatched_at' => null]);
        }
        if ($kind === 'claim') {
            DB::table('jobs')->delete();
            $request = DB::table('notification_dispatches')->sole();
            DB::table('notification_mail_claims')->insert([
                'notifiable_type' => $thread->user->getMorphClass(), 'notifiable_id' => $thread->user_id,
                'type' => $request->type, 'source_id' => $request->source_id,
                'status' => 'unknown', 'created_at' => now(),
            ]);
        }
        $tables = ['jobs', 'notification_dispatches', 'announcements', 'notification_mail_claims', 'notification_views'];
        $before = array_map(fn ($table) => DB::table($table)->count(), $tables);
        $migrations = glob(database_path('migrations/2026_12_16_00000[1-6]_*.php'));
        foreach (array_reverse($migrations) as $path) {
            $migration = require $path;
            try {
                $migration->down();
                $this->fail('Rollback should reject unresolved work.');
            } catch (\RuntimeException $failure) {
                $this->assertStringContainsString('rollback blocked', $failure->getMessage());
            }
        }
        $this->assertSame($before, array_map(fn ($table) => DB::table($table)->count(), $tables));
        $this->assertTrue(Schema::hasColumn('announcements', 'fanout_completed_at'));
    }

    public function test_rollback_guard_blocks_partially_expanded_chat_without_jobs(): void
    {
        $first = '01J00000000000000000000001';
        $last = '01J00000000000000000000002';
        $source = (string) Str::ulid();
        DB::table('notification_dispatches')->insert([
            'id' => $source, 'event_key' => $source, 'type' => NotificationType::ChatMessage->value,
            'source_id' => $source, 'context' => json_encode(['recipient_ids' => [$first, $last]]),
            'enqueued_at' => now(), 'fanout_cursor' => $first,
        ]);

        try {
            NotificationRollbackGuard::ensureDrained();
            $this->fail('Rollback must reject an incomplete chat expansion.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('notification_dispatches', $failure->getMessage());
        }

        DB::table('notification_dispatches')->update(['fanout_cursor' => $last]);
        NotificationRollbackGuard::ensureDrained();
    }

    private function reply(): QaThread
    {
        $thread = QaThread::factory()->create();
        app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => '回答']);

        return $thread;
    }

    private function makeAvailable(): void
    {
        DB::table('jobs')->whereNull('reserved_at')->update(['available_at' => now()->subSecond()->timestamp]);
    }

    private function expireReservation(): void
    {
        DB::table('jobs')->whereNotNull('reserved_at')->update(['reserved_at' => now()->subSeconds(181)->timestamp]);
    }

    private function runWorker(string $queue = 'notifications', string $mode = 'normal'): Process
    {
        $worker = $this->worker($queue, $mode);
        $worker->mustRun();

        return $worker;
    }

    private function waitForMarker(Process $worker, string $marker): void
    {
        $deadline = microtime(true) + 12;
        while ($worker->isRunning() && microtime(true) < $deadline) {
            if (str_contains($worker->getOutput(), $marker)) {
                return;
            }
            usleep(20_000);
        }

        $this->fail('Worker did not reach '.$marker.' '.$worker->getErrorOutput());
    }

    private function worker(string $queue = 'notifications', string $mode = 'normal'): Process
    {
        $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame('array', config('mail.default'));
        $script = <<<'WORKER'
            require 'vendor/autoload.php';
            $app = (new class { use Tests\CreatesApplication; })->createApplication();
            $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
            $db = $app['db']->connection();
            if ($db->selectOne('SELECT DATABASE() AS name')->name !== 'testing' || config('mail.default') !== 'array') {
                exit(98);
            }
            $mode = $argv[2];
            if ($mode === 'prepare-failure') {
                $app['events']->listen(Illuminate\Mail\Events\MessageSending::class, static fn () => throw new RuntimeException('test preparation'));
            }
            if (in_array($mode, ['unknown', 'observe', 'pause-mail', 'receipt-write-failure'], true)) {
                $app['events']->listen(Illuminate\Mail\Events\MessageSent::class, static function () use ($mode): void {
                    echo "TEST_MAIL_ACCEPTED\n";
                    if ($mode === 'pause-mail') {
                        sleep(15);
                    }
                    if ($mode === 'unknown') {
                        throw new RuntimeException('test uncertain receipt');
                    }
                });
            }
            if ($mode === 'receipt-write-failure') {
                $db->beforeExecuting(static function (string $sql, array $bindings): void {
                    if (str_starts_with($sql, 'update `notification_mail_claims`') && in_array('sent', $bindings, true)) {
                        throw new RuntimeException('receipt update blocked by test');
                    }
                });
            }
            if ($mode === 'observe-view-lock') {
                $db->beforeExecuting(static function (string $sql): void {
                    if (str_contains($sql, 'from `users`') && str_ends_with($sql, 'for update')) {
                        echo "TEST_RECIPIENT_LOCK\n";
                    }
                });
            }
            if ($mode === 'private-sql') {
                $db->beforeExecuting(static function (string $sql): void {
                    if (str_starts_with($sql, 'insert into `notifications`')) {
                        throw new Illuminate\Database\QueryException('mysql', 'insert into test values (?)',
                            ['TA05_PRIVATE_FIXTURE'], new RuntimeException('TA05_PRIVATE_FIXTURE'));
                    }
                });
            }
            if ($mode === 'pause-fanout') {
                $db->beforeExecuting(static function (string $sql): void {
                    if (str_starts_with($sql, 'update `announcements` set `fanout_cursor`')) {
                        echo "TEST_CHILD_INSERTED\n";
                        sleep(15);
                    }
                });
            }
            exit($kernel->call('queue:work', ['connection' => 'database', '--queue' => $argv[1], '--max-jobs' => 1, '--stop-when-empty' => true, '--sleep' => 0]));
            WORKER;

        return new Process([PHP_BINARY, '-r', $script, '--', $queue, $mode], base_path(), [
            'APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync', 'CACHE_DRIVER' => 'array', 'LOG_CHANNEL' => 'stderr',
        ], timeout: 18);
    }
}
