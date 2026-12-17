<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MeetingBookingConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame('array', config('mail.default'));
    }

    #[DataProvider('bookingOutcomes')]
    public function test_parallel_bookings_respect_the_first_transactions_outcome(bool $commit, bool $secondCoach): void
    {
        $certification = Certification::factory()->published()->create();
        $firstCoach = $this->createAvailableCoach($certification);
        if ($secondCoach) {
            $fallbackCoach = $this->createAvailableCoach($certification);
            Meeting::factory()->completed()->forCoach($fallbackCoach)->create([
                'scheduled_at' => now()->subDay()->startOfHour(),
            ]);
        }
        $this->createAvailableCoach();

        $first = $this->createEnrollment($certification);
        $second = $this->createEnrollment($certification);
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0)->format('Y-m-d\TH:i:s');
        $process = $this->bookingWorker($second, $scheduledAt);
        $initialWaits = $this->rowLockWaitCount();

        DB::beginTransaction();
        try {
            $this->actingAs($first->user)->postJson(route('meetings.store', $first), [
                'scheduled_at' => $scheduledAt,
                'topic' => '並行予約の先行リクエスト',
            ])->assertRedirect();
            $firstMeeting = Meeting::query()->where('student_id', $first->user_id)->sole();
            $this->assertSame($firstCoach->id, $firstMeeting->coach_id);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notification_dispatches', 1);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_mail_claims', 0);
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());

            $process->start();
            $observedWait = $this->waitForMeetingInsert($process, $initialWaits);
            if ($commit) {
                DB::commit();
            } else {
                DB::rollBack();
            }
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertMatchesRegularExpression('/^response=\d+$/m', $process->getOutput());
            preg_match('/^response=(\d+)$/m', $process->getOutput(), $result);

            $reserved = Meeting::query()->where('status', MeetingStatus::Reserved)->get();
            $this->assertCount($secondCoach ? 2 : 1, $reserved, 'There must be at most one active booking per coach and slot.');
            $this->assertSame($commit && ! $secondCoach ? 409 : 302, (int) $result[1]);
            $this->assertTrue($observedWait, 'The second connection must be executing the meetings INSERT while InnoDB reports a new row-lock wait.');
            $this->assertStringContainsString('attempts='.($secondCoach ? '2' : '1')."\n", $process->getOutput());
            $this->assertStringContainsString("mail=0\n", $process->getOutput());
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_dispatches', $reserved->count());
            $this->assertDatabaseCount('jobs', $reserved->count());
            $this->assertSame($reserved->count(), DB::table('jobs')->where('queue', 'notifications')->count());

            $deliveryWorker = $this->deliveryWorker($reserved->count());
            $deliveryWorker->mustRun();
            $this->assertDatabaseCount('jobs', 0);
            $this->assertSame('mail='.$reserved->count(), trim($deliveryWorker->getOutput()));

            $this->assertSame($commit, $reserved->contains('id', $firstMeeting->id));
            $secondMeeting = $reserved->firstWhere('student_id', $second->user_id);
            if ($commit && ! $secondCoach) {
                $this->assertNull($secondMeeting);
            } else {
                $this->assertSame(($fallbackCoach ?? $firstCoach)->id, $secondMeeting?->coach_id);
            }

            $this->assertDatabaseCount('meeting_quota_transactions', $reserved->count());
            $this->assertDatabaseCount('notifications', $reserved->count());
            $this->assertDatabaseCount('notification_mail_claims', $reserved->count());
            foreach ($reserved as $meeting) {
                $this->assertDatabaseHas('notification_dispatches', [
                    'source_id' => $meeting->id,
                    'recipient_id' => $meeting->coach_id,
                    'type' => NotificationType::MeetingReserved->value,
                ]);
                $this->assertDatabaseHas('meeting_quota_transactions', [
                    'id' => $meeting->meeting_quota_transaction_id,
                    'user_id' => $meeting->student_id,
                    'related_meeting_id' => $meeting->id,
                    'type' => MeetingQuotaTransactionType::Consumed->value,
                    'amount' => -1,
                ]);
                foreach (['notifications', 'notification_mail_claims'] as $table) {
                    $this->assertDatabaseHas($table, [
                        'source_id' => $meeting->id,
                        'notifiable_id' => $meeting->coach_id,
                        'type' => NotificationType::MeetingReserved->value,
                    ]);
                }
            }
        } finally {
            DB::rollBack(0);
            $process->stop(1);
            DB::disconnect();
        }
    }

    public static function bookingOutcomes(): array
    {
        return [
            'commit with one coach' => [true, false],
            'rollback with one coach' => [false, false],
            'commit with an available fallback coach' => [true, true],
        ];
    }

    public function test_retry_limit_returns_service_unavailable_when_a_coach_is_still_free(): void
    {
        $certification = Certification::factory()->published()->create();
        $this->createAvailableCoach($certification);
        $enrollment = $this->createEnrollment($certification);
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $inserts = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$inserts): void {
            if (str_starts_with($sql, 'insert into `meetings` ')) {
                $inserts++;

                throw $this->slotConflict($sql, $bindings);
            }
        });

        $this->actingAs($enrollment->user)->postJson(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ])->assertStatus(503);

        $this->assertSame(2, $inserts);
        $this->assertDatabaseCount('meetings', 0);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertDatabaseCount('notification_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_mail_claims', 0);
    }

    public function test_an_exception_after_commit_does_not_retry_the_booking(): void
    {
        $certification = Certification::factory()->published()->create();
        $this->createAvailableCoach($certification);
        $enrollment = $this->createEnrollment($certification);
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $failure = $this->slotConflict('insert into `meetings` values (?)', []);
        $raised = false;
        Event::listen(TransactionCommitted::class, function () use ($failure, &$raised): void {
            if (! $raised && DB::transactionLevel() === 0 && DB::table('jobs')->exists()) {
                $raised = true;
                throw $failure;
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($enrollment->user)->postJson(route('meetings.store', $enrollment), [
                'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ]);
            $this->fail('Expected the exception after commit to propagate.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        $this->assertDatabaseCount('notification_dispatches', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'notifications',
            '--once' => true,
        ])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_conflict_that_expires_the_slot_is_not_retried_or_reported_as_unavailable(int $expiresOnAttempt): void
    {
        $certification = Certification::factory()->published()->create();
        $this->createAvailableCoach($certification);
        $enrollment = $this->createEnrollment($certification);
        $slot = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $inserts = 0;

        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$inserts, $slot, $expiresOnAttempt): void {
            if (str_starts_with($sql, 'insert into `meetings` ')) {
                $inserts++;
                if ($inserts === $expiresOnAttempt) {
                    $this->travelTo($slot->copy()->addSecond());
                }

                throw $this->slotConflict($sql, $bindings);
            }
        });

        $this->travelTo($slot->copy()->subSecond());
        try {
            $this->actingAs($enrollment->user)->postJson(route('meetings.store', $enrollment), [
                'scheduled_at' => $slot->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ])->assertUnprocessable()->assertJsonPath('message', '指定された時刻は面談可能時間外です。別の時刻をお選びください。');

            $this->assertSame($expiresOnAttempt, $inserts);
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertDatabaseCount('notification_dispatches', 0);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_mail_claims', 0);
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        } finally {
            $this->travelBack();
        }
    }

    public function test_retry_limit_prioritizes_expiry_during_the_final_availability_read(): void
    {
        $certification = Certification::factory()->published()->create();
        $this->createAvailableCoach($certification);
        $enrollment = $this->createEnrollment($certification);
        $slot = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $inserts = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$inserts): void {
            if (str_starts_with($sql, 'insert into `meetings` ')) {
                $inserts++;

                throw $this->slotConflict($sql, $bindings);
            }
        });
        $occupancyReads = 0;
        DB::listen(function (QueryExecuted $query) use ($slot, &$occupancyReads): void {
            if (str_starts_with($query->sql, 'select `coach_id` from `meetings` ') && ++$occupancyReads === 3) {
                $this->travelTo($slot->copy()->addSecond());
            }
        });

        $this->travelTo($slot->copy()->subSecond());
        try {
            $this->actingAs($enrollment->user)->postJson(route('meetings.store', $enrollment), [
                'scheduled_at' => $slot->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ])->assertUnprocessable()->assertJsonPath('message', '指定された時刻は面談可能時間外です。別の時刻をお選びください。');

            $this->assertSame(3, $occupancyReads);
            $this->assertSame(2, $inserts);
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertDatabaseCount('notification_dispatches', 0);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_mail_claims', 0);
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        } finally {
            $this->travelBack();
        }
    }

    private function slotConflict(string $sql, array $bindings): UniqueConstraintViolationException
    {
        $message = "Duplicate entry 'test' for key 'meetings.meetings_active_slot_unique'";
        $previous = new PDOException($message);
        $previous->errorInfo = ['23000', 1062, $message];

        return new UniqueConstraintViolationException('mysql', $sql, $bindings, $previous);
    }

    private function bookingWorker(Enrollment $enrollment, string $scheduledAt): Process
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = (new class { use Tests\CreatesApplication; })->createApplication();
            $db = $app->make('db')->connection();
            $session = $db->selectOne('SELECT DATABASE() AS name, CONNECTION_ID() AS id');
            if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
                || $session->name !== 'testing' || $app['config']->get('mail.default') !== 'array') {
                throw new RuntimeException('Unsafe worker database or mail configuration.');
            }
            $db->statement('SET SESSION innodb_lock_wait_timeout = 10');
            echo "connection={$session->id}\n";
            $attempts = 0;
            $db->beforeExecuting(static function (string $sql) use (&$attempts): void {
                if (str_starts_with($sql, 'insert into `meetings` ')) {
                    $attempts++;
                }
            });
            $db->listen(static function (Illuminate\Database\Events\QueryExecuted $query): void {
                if (str_starts_with($query->sql, 'insert into `meetings` ')) {
                    echo "inserted\n";
                }
            });

            try {
                $app['auth']->guard('web')->setUser(App\Models\User::findOrFail($argv[2]));
                $request = Illuminate\Http\Request::create($argv[1], 'POST', [
                    'scheduled_at' => $argv[3],
                    'topic' => '並行予約の後続リクエスト',
                ], server: ['HTTP_ACCEPT' => 'application/json']);
                $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                echo 'response='.$response->getStatusCode()."\n";
                echo "attempts={$attempts}\n";
                echo 'mail='.$app['mail.manager']->mailer('array')->getSymfonyTransport()->messages()->count()."\n";
            } finally {
                $db->rollBack(0);
                $db->disconnect();
            }
            PHP;

        return new Process(
            [PHP_BINARY, '-r', $script, route('meetings.store', $enrollment), $enrollment->user_id, $scheduledAt],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array'],
            timeout: 20,
        );
    }

    private function deliveryWorker(int $jobCount): Process
    {
        // The worker's memory limit should apply to the worker, independently of PHPUnit.
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = (new class { use Tests\CreatesApplication; })->createApplication();
            $db = $app->make('db')->connection();
            if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
                || $db->selectOne('SELECT DATABASE() AS name')->name !== 'testing'
                || $app['config']->get('mail.default') !== 'array') {
                throw new RuntimeException('Unsafe worker database or mail configuration.');
            }

            $status = $app->make(Illuminate\Contracts\Console\Kernel::class)->call('queue:work', [
                'connection' => 'database',
                '--queue' => 'notifications',
                '--stop-when-empty' => true,
                '--max-jobs' => (int) $argv[1],
                '--sleep' => 0,
            ]);
            echo 'mail='.$app['mail.manager']->mailer('array')->getSymfonyTransport()->messages()->count()."\n";
            exit($status);
            PHP;

        return new Process(
            [PHP_BINARY, '-r', $script, $jobCount],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array'],
            timeout: 20,
        );
    }

    private function waitForMeetingInsert(Process $process, int $initialWaits): bool
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $running = $process->isRunning();
            $output = $process->getOutput();
            if (! $running || str_contains($output, "inserted\n")) {
                return false;
            }

            if (preg_match('/^connection=(\d+)$/m', $output, $connection)) {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $session) {
                    if ((int) $session->Id === (int) $connection[1] && $session->db === 'testing'
                        && str_starts_with($session->Info ?? '', 'insert into `meetings` ')
                        && $this->rowLockWaitCount() > $initialWaits) {
                        return true;
                    }
                }
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        return false;
    }

    private function rowLockWaitCount(): int
    {
        return (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_current_waits'")->Value;
    }

    private function createAvailableCoach(?Certification $certification = null): User
    {
        $coach = User::factory()->coach()->inProgress()->create();
        if ($certification !== null) {
            $certification->coaches()->attach($coach->id, [
                'id' => (string) Str::ulid(),
                'assigned_by_user_id' => User::factory()->admin()->create()->id,
                'assigned_at' => now(),
            ]);
        }
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();

        return $coach;
    }

    private function createEnrollment(Certification $certification): Enrollment
    {
        return Enrollment::factory()->for($certification)
            ->for(User::factory()->student()->inProgress()->create(['max_meetings' => 1]), 'user')
            ->learning()->create();
    }
}
