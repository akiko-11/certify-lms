<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Enums\CertificationStatus;
use App\Enums\NotificationType;
use App\Jobs\DeliverNotificationJob;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use App\Services\NotificationMailTransport;
use App\Services\NotificationReadService;
use App\UseCases\Chat\StoreMessageAction;
use App\UseCases\QaReply\StoreAction;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Throwable;

final class QueuedNotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public static function bridgeNotificationFake(): void
    {
        $transport = Mockery::mock(NotificationMailTransport::class);
        $transport->shouldReceive('send')->andReturnUsing(function (User $user, BusinessNotificationMail $mail, Closure $beforeSend): bool {
            if (! $beforeSend()) {
                return false;
            }
            Notification::sendNow($user, $mail);

            return true;
        });
        app()->instance(NotificationMailTransport::class, $transport);
    }

    /** Run available DB jobs in this test's application and return transient failures. */
    public static function drain(string $queue = 'notifications', bool $retry = false): array
    {
        self::assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        self::assertSame('array', config('mail.default'));
        $connection = Queue::connection('database');
        if ($retry) {
            DB::table('jobs')->where('queue', $queue)->where('attempts', '>', 0)->whereNull('reserved_at')
                ->update(['available_at' => now()->timestamp]);
        }

        $failures = [];
        while ($job = $connection->pop($queue)) {
            try {
                $job->fire();
                if (! $job->isDeletedOrReleased()) {
                    $job->delete();
                }
            } catch (Throwable $failure) {
                $job->release(config('notification_delivery.backoff.0'));
                $failures[] = $failure;
            }
        }

        return $failures;
    }

    public static function assertOneJobFailure(array $failures, string $job, string $cause): void
    {
        self::assertCount(1, $failures);
        self::assertStringStartsWith('Notification job '.$job.' failed for dispatch ', $failures[0]->getMessage());
        self::assertStringEndsWith('('.$cause.').', $failures[0]->getMessage());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_chat_recovers_from_child_enqueue_failure_without_resending(bool $lostParent): void
    {
        $sender = User::factory()->student()->create();
        $members = User::factory()->coach()->count(2)->create()->sortBy('id')->values();
        $room = ChatRoom::factory()->create();
        foreach ($members as $member) {
            ChatMember::factory()->for($room, 'chatRoom')->for($member)->create();
        }
        $message = app(StoreMessageAction::class)($sender, $room, ['body' => '送信']);
        $late = User::factory()->coach()->create();
        ChatMember::factory()->for($room, 'chatRoom')->for($late)->create();
        $fail = true;
        $inserts = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$fail, &$inserts): void {
            if ($fail && str_starts_with($sql, 'insert into `jobs`') && ++$inserts === 2) {
                throw new \RuntimeException('Injected child enqueue failure');
            }
        });

        self::assertOneJobFailure(self::drain(), 'ExpandChatNotificationJob', \RuntimeException::class);
        $this->assertDatabaseCount('notifications', 1);
        $fail = false;
        if ($lostParent) {
            $request = DB::table('notification_dispatches')->sole();
            DB::table('jobs')->delete();
            $this->artisan('notifications:enqueue-pending', ['--id' => $request->id])->assertSuccessful();
            $this->assertDatabaseCount('jobs', 1);
        }
        $this->assertSame([], self::drain(retry: true));

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseMissing('notifications', ['source_id' => $message->id, 'notifiable_id' => $late->id]);
        $this->assertCount(2, Mail::getSymfonyTransport()->messages());
    }

    public function test_legacy_mail_claim_suppresses_resend_without_becoming_sent(): void
    {
        $thread = QaThread::factory()->create();
        $reply = app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => '回答']);
        DB::table('notification_mail_claims')->insert([
            'source_id' => $reply->id, 'type' => NotificationType::QaReply->value,
            'notifiable_id' => $thread->user_id, 'notifiable_type' => $thread->user->getMorphClass(), 'created_at' => now(),
        ]);

        $this->assertSame([], self::drain());
        $this->assertDatabaseCount('notifications', 1);
        $this->assertNull(DB::table('notification_mail_claims')->sole()->status);
        $this->assertCount(0, Mail::getSymfonyTransport()->messages());
    }

    public function test_queued_reply_checks_access_again_before_creating_either_channel(): void
    {
        $thread = QaThread::factory()->create();
        app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => '回答']);
        $this->assertDatabaseCount('jobs', 1);
        $thread->certification->update(['status' => CertificationStatus::Draft]);

        $this->assertSame([], self::drain());
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_mail_claims', 0);
        $this->assertCount(0, Mail::getSymfonyTransport()->messages());
    }

    public function test_viewed_reply_is_created_read_without_marking_unseen_replies(): void
    {
        $thread = QaThread::factory()->create();
        $sender = User::factory()->student()->create();
        $action = app(StoreAction::class);
        $seen = $action($thread, $sender, ['body' => 'seen']);
        $unseen = $action($thread, $sender, ['body' => 'unseen']);
        app(NotificationReadService::class)->markDisplayed(
            $thread->user, NotificationType::QaReply, [$seen->id]
        );

        $this->assertSame([], self::drain());
        $this->assertNotNull($thread->user->notifications()->where('source_id', $seen->id)->sole()->read_at);
        $this->assertNull($thread->user->notifications()->where('source_id', $unseen->id)->sole()->read_at);
        $this->assertCount(2, Mail::getSymfonyTransport()->messages());
    }

    public function test_chat_early_read_is_scoped_to_displayed_message_room_and_recipient(): void
    {
        $viewer = User::factory()->student()->create();
        $other = User::factory()->coach()->create();
        $sender = User::factory()->coach()->create();
        $room = ChatRoom::factory()->create();
        $otherRoom = ChatRoom::factory()->create();
        foreach ([$room, $otherRoom] as $channel) {
            foreach ([$viewer, $other, $sender] as $member) {
                ChatMember::factory()->for($channel, 'chatRoom')->for($member)->create();
            }
        }

        $post = app(StoreMessageAction::class);
        $seen = $post($sender, $room, ['body' => 'seen']);
        $offScreen = $post($sender, $otherRoom, ['body' => 'different room']);
        $late = null;
        DB::connection()->beforeExecuting(function (string $sql) use ($post, $sender, $room, &$late): void {
            if ($late === null && str_starts_with($sql, 'insert into `notification_views`')) {
                $late = $post($sender, $room, ['body' => 'posted after selection']);
            }
        });

        $this->actingAs($viewer)->get(route('chat.show', $room))->assertOk();
        $this->assertNotNull($late);
        $this->assertSame([], self::drain());
        $this->assertNotNull($viewer->notifications()->where('source_id', $seen->id)->sole()->read_at);
        $this->assertNull($viewer->notifications()->where('source_id', $offScreen->id)->sole()->read_at);
        $this->assertNull($viewer->notifications()->where('source_id', $late->id)->sole()->read_at);
        $this->assertNull($other->notifications()->where('source_id', $seen->id)->sole()->read_at);
    }

    #[TestWith(['failover'])]
    #[TestWith(['roundrobin'])]
    public function test_composite_transport_is_rejected_before_delivery(string $transport): void
    {
        $thread = QaThread::factory()->create();
        config(['mail.default' => $transport, 'mail.mailers.'.$transport => [
            'transport' => $transport, 'mailers' => ['array', 'smtp'],
        ]]);

        try {
            app(NotificationMailTransport::class)->send(
                $thread->user, new BusinessNotificationMail('subject', 'summary', 'https://example.test', null),
                fn () => $this->fail('Transport started')
            );
            $this->fail('Composite transport was accepted');
        } catch (\RuntimeException $failure) {
            $this->assertSame('Unsupported notification mail transport.', $failure->getMessage());
        }
    }

    #[DataProvider('smtpOutcomes')]
    public function test_local_smtp_classifies_outcomes(bool $refuseRecipient, string $status, array $finalChunks = []): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $child = pcntl_fork();
        if ($child === 0) {
            $socket = stream_socket_accept($server, 8);
            if (! $socket) {
                posix_kill(getmypid(), SIGKILL);
                exit(2);
            }
            stream_set_timeout($socket, 5);
            fwrite($socket, "220 localhost test\r\n");
            $receivingData = false;
            while (($line = fgets($socket)) !== false) {
                if ($receivingData) {
                    if ($line === ".\r\n") {
                        foreach ($finalChunks as $chunk) {
                            fwrite($socket, $chunk);
                            usleep(10_000);
                        }
                        break;
                    }

                    continue;
                }
                if ($line === "DATA\r\n") {
                    fwrite($socket, "354 send data\r\n");
                    $receivingData = true;

                    continue;
                }
                $reply = match (true) {
                    $refuseRecipient && str_starts_with($line, 'RCPT TO:') => "450 recipient temporarily unavailable\r\n",
                    str_starts_with($line, 'QUIT') => "221 closing\r\n",
                    default => "250 localhost\r\n",
                };
                fwrite($socket, $reply);
                if (str_starts_with($line, 'QUIT')) {
                    break;
                }
            }
            fclose($socket);
            posix_kill(getmypid(), SIGKILL);
            exit(0);
        }
        fclose($server);
        $this->assertGreaterThan(0, $child);
        try {
            $thread = QaThread::factory()->create();
            app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => 'local fixture']);
            $original = config('mail.mailers.smtp');
            config(['mail.default' => 'smtp', 'mail.mailers.smtp' => [
                'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $port,
            ]]);
            try {
                $job = Queue::connection('database')->pop('notifications');
                try {
                    $job->fire();
                    $this->assertNotSame('retryable', $status);
                } catch (\RuntimeException $failure) {
                    $this->assertSame('retryable', $status);
                    $this->assertStringContainsString('SMTP temporarily rejected', $failure->getMessage());
                }
                $this->assertDatabaseHas('notification_mail_claims', ['status' => $status]);
            } finally {
                config(['mail.default' => 'array', 'mail.mailers.smtp' => $original]);
                Mail::purge('smtp');
            }
        } finally {
            if (pcntl_waitpid($child, $status, WNOHANG) === 0) {
                posix_kill($child, SIGKILL);
                pcntl_waitpid($child, $status);
            }
        }
    }

    public static function smtpOutcomes(): array
    {
        return [
            'explicit recipient refusal' => [true, 'retryable'],
            'complete acceptance split across writes' => [false, 'sent', ['25', "0 accepted\r", "\n"]],
            'complete final refusal' => [false, 'retryable', ["451 try later\r\n"]],
            'incomplete final refusal' => [false, 'unknown', ['451 incomplete']],
            'incomplete final acceptance' => [false, 'unknown', ['250 incomplete']],
            'unterminated multiline acceptance' => [false, 'unknown', ["250-first line\r\n"]],
            'complete multiline acceptance' => [false, 'sent', ["250-first line\r\n", "250 accepted\r\n"]],
            'complete multiline refusal' => [false, 'retryable', ["451-first line\r\n", "451 try later\r\n"]],
            'connection lost before final acceptance response' => [false, 'unknown'],
        ];
    }

    public function test_duplicate_recipient_jobs_keep_original_notification_and_send_once(): void
    {
        $thread = QaThread::factory()->create();
        app(StoreAction::class)($thread, User::factory()->student()->create(), ['body' => '回答']);
        $dispatch = DB::table('notification_dispatches')->sole();
        $this->assertSame([], self::drain());
        $notice = $thread->user->notifications()->sole();
        $notice->markAsRead();

        Bus::dispatch(new DeliverNotificationJob($dispatch->id, $thread->user_id, NotificationType::QaReply));
        $this->assertSame([], self::drain());

        $this->assertSame($notice->id, $thread->user->notifications()->sole()->id);
        $this->assertNotNull($notice->fresh()->read_at);
        $this->assertCount(1, Mail::getSymfonyTransport()->messages());
    }
}
