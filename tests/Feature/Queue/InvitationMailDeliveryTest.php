<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Enums\InvitationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\SendInvitationMailJob;
use App\Models\Invitation;
use App\Models\InvitationMailDelivery;
use App\Models\User;
use App\Services\NotificationMailTransport;
use App\Services\NotificationSmtpTemporaryRejection;
use App\UseCases\Auth\IssueInvitationAction;
use App\UseCases\Auth\OnboardAction;
use App\UseCases\Auth\RevokeInvitationAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InvitationMailDeliveryTest extends TestCase
{
    use DatabaseMigrations;

    protected function afterRefreshingDatabase(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
            DB::table('jobs')->where('queue', 'invitation-mail')->delete();
            DB::table('failed_jobs')->where('queue', 'invitation-mail')->delete();
        });
    }

    public function test_invitation_is_enqueued_only_after_the_outer_commit(): void
    {
        Mail::fake();
        DB::beginTransaction();

        try {
            $invitation = $this->issue();
            Mail::assertNothingOutgoing();
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseHas('invitation_mail_deliveries', [
                'invitation_id' => $invitation->id,
                'enqueued_at' => null,
            ]);
            DB::commit();
        } finally {
            DB::rollBack(0);
        }

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'invitation-mail']);
        Mail::assertNothingOutgoing();
    }

    public function test_rollback_discards_both_invitation_and_delivery_request(): void
    {
        Mail::fake();
        DB::beginTransaction();

        try {
            $invitation = $this->issue();
            Mail::assertNothingOutgoing();
        } finally {
            DB::rollBack(0);
        }

        $this->assertDatabaseMissing('invitations', ['id' => $invitation->id]);
        $this->assertDatabaseMissing('invitation_mail_deliveries', ['invitation_id' => $invitation->id]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_enqueue_failure_leaves_a_request_that_can_be_recovered_once(): void
    {
        Mail::fake();
        $manager = Queue::getFacadeRoot();
        Queue::shouldReceive('connection')->with('database')->once()->andThrow(new RuntimeException('queue unavailable'));

        try {
            $invitation = $this->issue();
            Mail::assertNothingOutgoing();
        } finally {
            Queue::swap($manager);
        }

        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'enqueued_at' => null,
        ]);
        $this->assertDatabaseCount('jobs', 0);

        $this->artisan('invitations:enqueue-pending', ['--id' => $invitation->id])->assertSuccessful();
        $this->artisan('invitations:enqueue-pending', ['--id' => $invitation->id])->assertSuccessful();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'invitation-mail']);
    }

    public function test_database_worker_sends_to_the_expected_recipient_and_skips_invalid_or_duplicate_jobs(): void
    {
        $invitation = $this->issue();
        $expiresAt = $invitation->expires_at->timestamp;
        $admin = User::factory()->admin()->create();
        $replacement = app(IssueInvitationAction::class)($invitation->email, UserRole::Coach, null, $admin, force: true);
        Queue::connection('database')->push(new SendInvitationMailJob($replacement->id), queue: 'invitation-mail');

        $this->assertWorkerResult($this->worker(id: $replacement->id), ['messages' => 1, 'matches' => true]);

        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'skipped']);
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $replacement->id, 'status' => 'sent']);
        $this->assertSame($expiresAt, $invitation->fresh()->expires_at->timestamp);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_uncertain_handoff_is_recorded_and_normal_retry_does_not_send(): void
    {
        $invitation = $this->issue();
        $secret = 'synthetic-sensitive-transport-details';
        $transport = $this->mock(NotificationMailTransport::class);
        $transport->shouldReceive('sendMailable')->once()->andReturnUsing(function ($mail, $beforeSend) use ($secret): never {
            $this->assertTrue($beforeSend());
            throw new RuntimeException($secret);
        });

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->run();
        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'unknown',
            'failure_reason' => 'delivery_unknown',
        ]);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringNotContainsString($secret, $failed->exception);
        $this->assertStringNotContainsString($invitation->email, $failed->payload);
        $this->assertDatabaseCount('jobs', 0);

        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'unknown']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_temporary_rejection_releases_the_job_for_a_safe_retry(): void
    {
        $invitation = $this->issue();
        $transport = $this->mock(NotificationMailTransport::class);
        $transport->shouldReceive('sendMailable')->once()->andReturnUsing(function ($mail, $beforeSend): never {
            $this->assertTrue($beforeSend());
            throw new NotificationSmtpTemporaryRejection;
        });

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->run();

        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'pending',
            'failure_reason' => 'temporary_transport_failure',
        ]);
        $queued = DB::table('jobs')->sole();
        $this->assertSame(1, (int) $queued->attempts);
        $this->assertEqualsWithDelta(now()->timestamp + 10, (int) $queued->available_at, 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        $transport->shouldReceive('sendMailable')->once()->andReturnUsing(fn ($mail, $beforeSend): bool => $beforeSend());

        $this->travel(11)->seconds();
        try {
            $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->assertSuccessful();
        } finally {
            $this->travelBack();
        }

        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'sent']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_exhausted_safe_failure_is_recorded_and_can_be_retried(): void
    {
        $invitation = $this->issue();
        $transport = $this->mock(NotificationMailTransport::class);
        $transport->shouldReceive('sendMailable')->once()->andReturnUsing(function ($mail, $beforeSend): never {
            $this->assertTrue($beforeSend());
            throw new NotificationSmtpTemporaryRejection;
        });
        DB::table('jobs')->where('queue', 'invitation-mail')->update(['attempts' => 3]);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->run();
        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'failed',
            'failure_reason' => 'retry_exhausted',
        ]);
        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();

        $transport->shouldReceive('sendMailable')->once()->andReturnUsing(fn ($mail, $beforeSend): bool => $beforeSend());
        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'sent']);
    }

    public function test_expired_sending_lease_is_closed_as_unknown_without_another_send(): void
    {
        $invitation = $this->issue();
        DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->update([
            'status' => 'sending',
            'lease_expires_at' => now()->subSecond(),
        ]);
        $this->mock(NotificationMailTransport::class)->shouldNotReceive('sendMailable');

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->run();

        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'unknown',
            'failure_reason' => 'lease_expired_sending',
        ]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_invitation_rolls_back_when_the_delivery_request_cannot_be_saved(): void
    {
        Mail::fake();
        $event = 'eloquent.creating: '.InvitationMailDelivery::class;
        Event::listen($event, static fn () => false);

        try {
            $this->issue();
            $this->fail('The invitation succeeded without a delivery request.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Could not save the invitation mail delivery request.', $failure->getMessage());
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseMissing('users', ['email' => 'delivery@example.test']);
        $this->assertDatabaseCount('invitations', 0);
        $this->assertDatabaseCount('invitation_mail_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_enqueue_rolls_back_the_job_when_the_enqueue_marker_cannot_be_saved(): void
    {
        Mail::fake();
        $event = 'eloquent.updating: '.InvitationMailDelivery::class;
        Event::listen($event, static fn () => false);

        try {
            $invitation = $this->issue();
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'enqueued_at' => null,
        ]);

        $this->artisan('invitations:enqueue-pending', ['--id' => $invitation->id])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_permanent_pre_transport_rejection_is_failed_without_retry(): void
    {
        $invitation = $this->issue();
        $this->mock(NotificationMailTransport::class)->shouldReceive('sendMailable')->once()
            ->andThrow(new TransportException('synthetic-permanent-smtp-rejection', 535));

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->run();

        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'failed',
            'failure_reason' => 'delivery_failed',
        ]);
        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringNotContainsString('synthetic-permanent-smtp-rejection', $failed->exception);

        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'failed']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_isolated_worker_sends_new_invitation_and_skips_all_ineligible_invitations(): void
    {
        $valid = $this->issue();
        $expiresAt = $valid->expires_at->timestamp;
        foreach ([InvitationStatus::Revoked, InvitationStatus::Accepted, InvitationStatus::Pending, null] as $index => $status) {
            $invalid = $this->issue("ineligible{$index}@example.test");
            if ($status === null) {
                $invalid->user->update(['status' => UserStatus::InProgress]);
            } elseif ($status === InvitationStatus::Pending) {
                $invalid->update(['expires_at' => now()->subSecond()]);
            } else {
                $invalid->update(['status' => $status]);
            }
        }

        $this->assertWorkerResult($this->worker(id: $valid->id), ['messages' => 1, 'matches' => true]);
        $this->assertSame(4, InvitationMailDelivery::query()->where('status', 'skipped')->count());
        $this->assertSame($expiresAt, $valid->fresh()->expires_at->timestamp);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_commit_callback_and_manual_recovery_contend_without_duplicate_insertion(): void
    {
        Mail::fake();
        $manager = Queue::getFacadeRoot();
        Queue::shouldReceive('connection')->with('database')->once()->andThrow(new RuntimeException('initial enqueue unavailable'));
        try {
            $invitation = $this->issue();
        } finally {
            Queue::swap($manager);
        }

        $automatic = $this->worker('enqueue', $invitation->id);
        $manual = $this->worker('recover', $invitation->id);
        DB::beginTransaction();

        try {
            InvitationMailDelivery::query()->lockForUpdate()->findOrFail($invitation->id);
            $automatic->start();
            $manual->start();
            $this->waitForOutput($automatic, 'READY');
            $this->waitForOutput($manual, 'READY');
            $this->assertDatabaseCount('jobs', 0);
            $this->assertTrue($automatic->isRunning());
            $this->assertTrue($manual->isRunning());
            DB::commit();

            $this->assertSame(0, $automatic->wait());
            $this->assertSame(0, $manual->wait());
        } finally {
            DB::rollBack(0);
            $automatic->stop(0);
            $manual->stop(0);
        }

        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotNull(InvitationMailDelivery::findOrFail($invitation->id)->enqueued_at);
    }

    #[TestWith(['revoke'])]
    #[TestWith(['resend'])]
    #[TestWith(['accept'])]
    public function test_committed_invitation_change_prevents_a_waiting_worker_from_sending(string $change): void
    {
        $invitation = $this->issue();
        $admin = User::factory()->admin()->create();
        $worker = $this->worker('before-send-claim', $invitation->id);
        $input = new InputStream;
        $worker->setInput($input);
        $replacement = null;
        DB::beginTransaction();

        try {
            if ($change === 'resend') {
                $replacement = app(IssueInvitationAction::class)($invitation->email, UserRole::Coach, null, $admin, force: true);
            } elseif ($change === 'accept') {
                app(OnboardAction::class)($invitation, [
                    'name' => 'Invited Coach',
                    'password' => 'unused-test-password',
                    'meeting_url' => 'https://example.test/meeting',
                ]);
            } else {
                app(RevokeInvitationAction::class)($invitation, $admin);
            }

            $worker->start();
            $this->waitForOutput($worker, 'CLAIM');
            DB::commit();
            $input->write("\n");
            $input->close();

            $this->assertSame(0, $worker->wait());
            $this->assertSame('skipped', InvitationMailDelivery::findOrFail($invitation->id)->status->value);
            $this->assertStringContainsString($replacement ? '"messages":1' : '"messages":0', $worker->getOutput());
            if ($replacement !== null) {
                $this->assertSame('sent', InvitationMailDelivery::findOrFail($replacement->id)->status->value);
            }
        } finally {
            DB::rollBack(0);
            $worker->stop(0);
        }
    }

    public function test_worker_can_finish_its_committed_send_claim_after_revocation_without_duplicates(): void
    {
        $invitation = $this->issue();
        $worker = $this->worker('after-send-claim', $invitation->id);
        $input = new InputStream;
        $worker->setInput($input);
        $worker->start();

        try {
            $this->waitForOutput($worker, 'SENDING');
            $this->assertSame('sending', InvitationMailDelivery::findOrFail($invitation->id)->status->value);

            // Cancellation and duplicate processing must finish while the first worker is paused before transport.
            app(RevokeInvitationAction::class)($invitation, User::factory()->admin()->create());
            Queue::connection('database')->push(new SendInvitationMailJob($invitation->id), queue: 'invitation-mail');
            $this->assertWorkerResult($this->worker(), ['messages' => 0, 'matches' => false]);

            $input->write("\n");
            $input->close();
            $this->assertSame(0, $worker->wait());
            $this->assertStringContainsString('"messages":1', $worker->getOutput());
            $this->assertSame('sent', InvitationMailDelivery::findOrFail($invitation->id)->status->value);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            $worker->stop(0);
        }
    }

    #[TestWith(['preparing', 'PREPARING', 'sent'])]
    #[TestWith(['sending', 'SENDING', 'unknown'])]
    #[TestWith(['accepted', 'ACCEPTED', 'unknown'])]
    public function test_stopped_worker_lease_is_reconciled_without_duplicate_delivery(string $mode, string $marker, string $terminal): void
    {
        $invitation = $this->issue();
        [$smtp, $port] = $mode === 'accepted' ? $this->startSmtp('success') : [null, 0];
        $original = DB::table('jobs')->sole();
        $paused = $this->worker($mode, $invitation->id, $port);
        $paused->start();

        try {
            $this->waitForOutput($paused, $marker);
            if ($smtp !== null) {
                $this->assertSame(0, $smtp->wait());
                $this->assertStringContainsString('SMTP_ACCEPTED', $smtp->getOutput());
            }

            $owned = InvitationMailDelivery::findOrFail($invitation->id);
            $this->assertSame($mode === 'preparing' ? 'preparing' : 'sending', $owned->status->value);
            $this->assertNotNull($owned->attempt_token);
            $this->assertNotNull($owned->job_owner);
            Queue::connection('database')->push(new SendInvitationMailJob($invitation->id), queue: 'invitation-mail');

            $this->assertWorkerResult($this->worker(), ['messages' => 0, 'matches' => false]);
            $unchanged = $owned->fresh();
            $this->assertSame($owned->attempt_token, $unchanged->attempt_token);
            $this->assertSame($owned->job_owner, $unchanged->job_owner);
            $this->assertSame($owned->status, $unchanged->status);
            $this->assertTrue($paused->isRunning());
        } finally {
            if ($paused->isRunning()) {
                $paused->signal(SIGKILL);
                $paused->wait();
            }
            $smtp?->stop(0);
        }

        $this->assertTrue($paused->hasBeenSignaled());
        $this->assertSame(SIGKILL, $paused->getTermSignal());

        // Age only this fixture's reservation and lease, equivalent to waiting retry_after.
        DB::table('jobs')->where('id', $original->id)->update(['reserved_at' => now()->timestamp - 181]);
        DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->update(['lease_expires_at' => now()->subSecond()]);
        $sent = $terminal === 'sent';
        $this->assertWorkerResult($this->worker(id: $invitation->id), ['messages' => (int) $sent, 'matches' => $sent]);

        $settled = $owned->fresh();
        $this->assertSame($terminal, $settled->status->value);
        if ($sent) {
            $this->assertNotSame($owned->attempt_token, $settled->attempt_token);
            $this->assertSame($owned->job_owner, $settled->job_owner);
            Queue::connection('database')->push(new SendInvitationMailJob($invitation->id), queue: 'invitation-mail');
        } else {
            $failed = DB::table('failed_jobs')->sole();
            $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        }
        $this->assertWorkerResult($this->worker(), ['messages' => 0, 'matches' => false]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_stale_receipt_cannot_overwrite_a_different_attempt_token(): void
    {
        $invitation = $this->issue();
        $replacementToken = (string) Str::uuid();
        $replacementOwner = (string) Str::uuid();
        $this->mock(NotificationMailTransport::class)->shouldReceive('sendMailable')->once()
            ->andReturnUsing(function ($mail, $beforeSend) use ($invitation, $replacementToken, $replacementOwner): bool {
                $this->assertTrue($beforeSend());
                DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->update([
                    'attempt_token' => $replacementToken,
                    'job_owner' => $replacementOwner,
                ]);

                return true;
            });

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'invitation-mail', '--once' => true])->assertSuccessful();
        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'sending',
            'attempt_token' => $replacementToken,
            'job_owner' => $replacementOwner,
            'sent_at' => null,
        ]);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_loopback_smtp_retries_four_times_then_can_be_safely_requeued(): void
    {
        $invitation = $this->issue();
        foreach ([10, 30, 60, null] as $index => $delay) {
            $this->runSmtpWorker('temporary', $invitation);
            if ($delay !== null) {
                $job = DB::table('jobs')->sole();
                $this->assertSame($index + 1, (int) $job->attempts);
                $this->assertEqualsWithDelta(now()->timestamp + $delay, (int) $job->available_at, 2);
                DB::table('jobs')->where('id', $job->id)->update(['available_at' => now()->timestamp]);
            }
        }

        $this->assertDatabaseHas('invitation_mail_deliveries', [
            'invitation_id' => $invitation->id,
            'status' => 'failed',
            'failure_reason' => 'retry_exhausted',
        ]);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertPrivateDataAbsent($invitation, $failed->payload.$failed->exception);
        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $this->assertWorkerResult($this->worker(id: $invitation->id), ['messages' => 1, 'matches' => true]);
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'sent']);
    }

    #[TestWith(['permanent', 'failed'])]
    #[TestWith(['disconnect', 'unknown'])]
    public function test_loopback_smtp_terminal_failure_cannot_be_requeued_for_sending(string $mode, string $status): void
    {
        $invitation = $this->issue();
        $this->assertPrivateDataAbsent($invitation, DB::table('jobs')->sole()->payload);
        $this->runSmtpWorker($mode, $invitation);

        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => $status]);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertPrivateDataAbsent($invitation, $failed->payload.$failed->exception);
        $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
        $this->assertWorkerResult($this->worker(), ['messages' => 0, 'matches' => false]);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function waitForOutput(Process $process, string $marker): void
    {
        $this->assertTrue($process->waitUntil(static fn ($type, $output): bool => str_contains($output, $marker)), "Missing worker marker: {$marker}");
    }

    private function startSmtp(string $mode): array
    {
        $process = new Process([PHP_BINARY, base_path('tests/Support/invitation-smtp-server.php'), $mode], timeout: 15);
        $process->start();
        try {
            $this->waitForOutput($process, '127.0.0.1:');
            $this->assertSame(1, preg_match('/^127\.0\.0\.1:(\d+)/', $process->getOutput(), $matches));

            return [$process, (int) $matches[1]];
        } catch (\Throwable $failure) {
            $process->stop(0);

            throw $failure;
        }
    }

    private function runSmtpWorker(string $mode, Invitation $invitation): void
    {
        [$server, $port] = $this->startSmtp($mode);
        $worker = $this->worker(smtpPort: $port);
        try {
            $this->assertSame(0, $worker->run());
            $this->assertSame(0, $server->wait());
            $this->assertPrivateDataAbsent($invitation, $worker->getOutput().$worker->getErrorOutput());
        } finally {
            $worker->stop(0);
            $server->stop(0);
        }
    }

    private function assertPrivateDataAbsent(Invitation $invitation, string $output): void
    {
        $this->assertFalse(str_contains($output, $invitation->email), 'Queuing data contains the recipient');
        $this->assertFalse(str_contains($output, 'signature='), 'Queuing data contains a signed URL');
        $this->assertFalse(str_contains($output, 'アカウントを作成する'), 'Queuing data contains the rendered mail');
        $this->assertFalse(str_contains($output, 'synthetic-private-smtp-response'), 'Queuing data contains the SMTP response');
        foreach (['TEST_DB_PASSWORD', 'APP_KEY', 'MAIL_PASSWORD'] as $key) {
            $secret = Env::get($key);
            if (is_string($secret) && $secret !== '') {
                $this->assertFalse(str_contains($output, $secret), 'Queuing data contains a credential');
            }
        }
    }

    private function assertWorkerResult(Process $process, array $expected): void
    {
        $process->run();
        $this->assertSame(0, $process->getExitCode(), 'Invitation worker exit status');
        $this->assertSame($expected, json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR));
    }

    private function worker(string $mode = 'normal', string $id = '', int $smtpPort = 0): Process
    {
        return new Process([PHP_BINARY, base_path('tests/Support/invitation-mail-worker.php'), $mode, $id, $smtpPort], base_path(), [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => 'testing',
            'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'stderr',
        ], timeout: 20);
    }

    private function issue(string $email = 'delivery@example.test'): Invitation
    {
        return app(IssueInvitationAction::class)($email, UserRole::Coach, null, User::factory()->admin()->create());
    }
}
