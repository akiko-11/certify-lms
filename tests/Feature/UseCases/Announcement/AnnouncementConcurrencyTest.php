<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Announcement;

use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\UseCases\Announcement\StoreAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

final class AnnouncementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_outer_commit_releases_rows_before_sending_and_rollback_never_sends(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $action = app(StoreAction::class);
        $this->connectPeer();
        $sendAttempts = 0;
        $observation = null;
        $observationFailure = null;
        Notification::shouldReceive('sendNow')->once()->andReturnUsing(function () use ($student, &$sendAttempts, &$observation, &$observationFailure): void {
            $sendAttempts++;
            try {
                $this->onPeer(function () use ($student, &$observation): void {
                    $observation = DB::transaction(fn () => [
                        'history' => DB::table('announcements')->count(),
                        'notifications' => DB::table('notifications')->count(),
                        'locked_recipient' => User::query()->lockForUpdate()->find($student->id)?->id,
                    ]);
                });
            } catch (Throwable $failure) {
                $observationFailure = $failure;
            }
        });

        try {
            DB::beginTransaction();
            $action($admin, $this->data());
            $this->onPeer(fn () => $this->assertSame(0, DB::table('announcements')->count()));
            $this->assertSame(0, $sendAttempts);
            DB::rollBack();
            $this->assertSame(0, $sendAttempts);
            $this->assertDatabaseCount('announcements', 0);
            $this->assertDatabaseCount('notifications', 0);

            DB::beginTransaction();
            $action($admin, $this->data());
            $this->onPeer(fn () => $this->assertSame(0, DB::table('announcements')->count()));
            $this->assertSame(0, $sendAttempts);
            DB::commit();

            $this->assertSame(1, $sendAttempts);
            $this->assertNull($observationFailure, $observationFailure?->getMessage() ?? '');
            $this->assertSame([
                'history' => 1,
                'notifications' => 1,
                'locked_recipient' => $student->id,
            ], $observation);
        } finally {
            DB::rollBack(0);
            DB::purge('announcement_peer');
        }
    }

    public function test_same_token_and_read_all_wait_for_uncommitted_dispatch(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $action = app(StoreAction::class);
        $data = $this->data();
        $this->connectPeer();
        $checked = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$checked, $action, $admin, $student, $data): void {
            if ($checked || ! str_starts_with($sql, 'insert into `notifications`')) {
                return;
            }
            $checked = true;
            $this->onPeer(function () use ($action, $admin, $student, $data): void {
                foreach ([fn () => $action($admin, $data), fn () => app(MarkAllAsReadAction::class)($student)] as $attempt) {
                    try {
                        $attempt();
                        $this->fail('The uncommitted dispatch should hold this lock.');
                    } catch (QueryException $failure) {
                        $this->assertEquals(1205, $failure->errorInfo[1]);
                    }
                }
            });
        });

        try {
            app(MarkAllAsReadAction::class)($student);
            $action($admin, $data);
            $this->assertTrue($checked);
            $this->assertNull($student->notifications()->sole()->read_at);
            $this->onPeer(fn () => $action($admin, $data));
            $this->onPeer(fn () => app(MarkAllAsReadAction::class)($student));
            $this->assertNotNull($student->notifications()->sole()->read_at);
            $this->assertDatabaseCount('announcements', 1);
            Notification::assertSentToTimes($student, BusinessNotificationMail::class, 1);
        } finally {
            DB::purge('announcement_peer');
        }
    }

    public function test_peer_changes_are_checked_before_target_rows_are_locked(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $withdrawn = Enrollment::factory()->learning()->for($certification)->create();
        $graduated = Enrollment::factory()->learning()->for($certification)->create();
        $removed = Enrollment::factory()->learning()->for($certification)->create();
        $remaining = Enrollment::factory()->learning()->for($certification)->create();
        $this->connectPeer();
        $attempts = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$attempts, $certification, $withdrawn, $graduated, $removed): void {
            if (! str_starts_with($sql, 'insert into `announcements`')) {
                return;
            }
            if (++$attempts === 2) {
                $this->onPeer(fn () => Certification::query()->whereKey($certification->id)->update(['status' => 'draft']));

                return;
            }
            $this->onPeer(function () use ($withdrawn, $graduated, $removed): void {
                User::query()->findOrFail($withdrawn->user_id)->delete();
                User::query()->whereKey($graduated->user_id)->update(['status' => UserStatus::Graduated->value]);
                Enrollment::query()->findOrFail($removed->id)->delete();
            });
        });

        try {
            $data = array_replace($this->data(), ['target_type' => 'certification', 'target_certification_id' => $certification->id]);
            app(StoreAction::class)($admin, $data);
            $this->assertSame($remaining->user_id, DB::table('notifications')->sole()->notifiable_id);

            try {
                app(StoreAction::class)($admin, array_replace($data, ['submission_token' => (string) Str::uuid()]));
                $this->fail('The changed certification should be rejected.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('target_certification_id', $failure->errors());
            }
            $this->assertSame(2, $attempts);
            $this->assertDatabaseCount('announcements', 1);
        } finally {
            DB::purge('announcement_peer');
        }
    }

    #[DataProvider('nonTokenUniqueViolations')]
    public function test_non_token_unique_violation_is_not_a_replay_even_if_a_peer_commits_the_token(string $table): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $data = $this->data();
        $primaryName = DB::connection()->getName();
        $this->connectPeer();

        $existingHistoryCount = 0;
        if ($table === 'announcements') {
            $existing = Announcement::factory()->create(['created_by_user_id' => $admin->id]);
            $existingHistoryCount = 1;
            Announcement::creating(function (Announcement $announcement) use ($existing, $primaryName): void {
                if ($announcement->getConnection()->getName() === $primaryName) {
                    $announcement->id = $existing->id;
                }
            });
        } else {
            User::factory()->student()->count(2)->create();
            $duplicateId = (string) Str::uuid();
            DatabaseNotification::creating(function (DatabaseNotification $notification) use ($duplicateId): void {
                $notification->id = $duplicateId;
            });
        }

        // The peer claims the same token in the interval immediately after the failed transaction rolls back.
        $winnerId = null;
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use ($primaryName, $data, $admin, &$winnerId): void {
            if ($event->connection->getName() === $primaryName && $winnerId === null) {
                $this->onPeer(function () use ($data, $admin, &$winnerId): void {
                    $winnerId = Announcement::factory()->create([
                        'submission_token' => $data['submission_token'],
                        'created_by_user_id' => $admin->id,
                        'title' => '別接続で確定した履歴',
                    ])->id;
                });
            }
        });

        try {
            try {
                app(StoreAction::class)($admin, $data);
                $this->fail('A different unique constraint violation must not be reported as a replay.');
            } catch (UniqueConstraintViolationException $failure) {
                $this->assertStringContainsString('insert into `'.$table.'`', $failure->getSql());
                $this->assertEquals(1062, $failure->errorInfo[1]);
            }
            $this->assertNotNull($winnerId);
            $this->assertDatabaseHas('announcements', ['id' => $winnerId, 'submission_token' => $data['submission_token']]);
            $this->assertDatabaseCount('announcements', $existingHistoryCount + 1);
            $this->assertDatabaseCount('notifications', 0);
            Notification::assertNothingSent();
        } finally {
            DB::purge('announcement_peer');
        }
    }

    public static function nonTokenUniqueViolations(): array
    {
        return [
            'history primary key' => ['announcements'],
            'notification primary key' => ['notifications'],
        ];
    }

    public function test_dispatch_waits_for_an_uncommitted_read_all(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $this->connectPeer();
        $peer = DB::connection('announcement_peer');
        $primary = DB::connection();
        $timeout = (int) $primary->selectOne('select @@session.innodb_lock_wait_timeout as timeout')->timeout;
        $primary->statement('set session innodb_lock_wait_timeout = 1');
        $data = $this->data();

        try {
            $peer->beginTransaction();
            $this->onPeer(fn () => app(MarkAllAsReadAction::class)($student));
            try {
                app(StoreAction::class)($admin, $data);
                $this->fail('Dispatch must wait until read-all releases the recipient lock.');
            } catch (QueryException $failure) {
                $this->assertEquals(1205, $failure->errorInfo[1]);
            }
            $this->assertDatabaseCount('announcements', 0);
            Notification::assertNothingSent();
            $peer->commit();
            app(StoreAction::class)($admin, $data);
            $this->assertNull($student->notifications()->sole()->read_at);
        } finally {
            $peer->rollBack(0);
            DB::purge('announcement_peer');
            $primary->statement('set session innodb_lock_wait_timeout = '.$timeout);
        }
    }

    private function connectPeer(): void
    {
        // Eloquent uses the connection's configured name for model writes.
        config(['database.connections.announcement_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'announcement_peer'])]);
        DB::connection('announcement_peer')->statement('set session innodb_lock_wait_timeout = 1');
    }

    private function onPeer(callable $callback): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('announcement_peer');
        try {
            $callback();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function data(): array
    {
        return [
            'title' => '配信の順序',
            'body' => '通知の本文',
            'target_type' => 'all_students',
            'submission_token' => (string) Str::uuid(),
        ];
    }
}
