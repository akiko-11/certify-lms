<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Notification;

use App\Enums\MeetingStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\RawMessage;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\TestCase;
use Throwable;

final class MeetingReminderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_window_delivers_to_both_participants_once_and_uses_literal_notification_content(): void
    {
        $topic = '<b>相談</b> [確認](https://outside.example.test) &lt;script&gt;';
        $meeting = $this->meeting(['topic' => $topic]);
        $meeting->enrollment->certification->update(['name' => '基本情報技術者試験']);
        Enrollment::factory()->create(['certification_id' => $meeting->enrollment->certification_id]);
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $meeting->enrollment->certification_id,
            'user_id' => User::factory()->coach(),
        ]);
        User::factory()->admin()->create();
        Log::spy();

        $this->runReminder();
        $this->runReminder();
        $this->travelTo(Carbon::parse('2026-12-11 14:00:00', 'Asia/Tokyo'));
        $this->runReminder('one_hour_before');
        $this->runReminder('one_hour_before');

        $this->assertDatabaseCount('notifications', 4);
        $this->assertDatabaseCount('notification_mail_claims', 4);
        $summary = '基本情報技術者試験 / '.$topic;
        $titles = [
            'meeting_reminder_eve' => '前日リマインド: 12月11日(金) 15:00',
            'meeting_reminder_one_hour_before' => '1時間前リマインド: 12月11日(金) 15:00',
        ];
        foreach ([$meeting->student, $meeting->coach] as $user) {
            foreach ($titles as $type => $title) {
                $notice = $user->notifications()->where('type', $type)->where('source_id', $meeting->id)->sole();
                $this->assertSame('meeting_reminder', $notice->data['notification_type']);
                $this->assertSame($title, $notice->data['title']);
                $this->assertSame($summary, $notice->data['message']);
                $this->assertDatabaseHas('notification_mail_claims', [
                    'type' => $type, 'source_id' => $meeting->id, 'notifiable_id' => $user->id,
                ]);
            }
        }

        $this->assertCount(4, $this->messages());
        $subjectsByRecipient = [];
        foreach ($this->messages() as $message) {
            $mail = $message->getOriginalMessage();
            $this->assertCount(1, $mail->getTo());
            $subjectsByRecipient[$mail->getTo()[0]->getAddress()][] = $mail->getSubject();
            $doc = new DOMDocument;
            $doc->loadHTML('<?xml encoding="UTF-8">'.$mail->getHtmlBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($doc);
            $url = 'https://lms.example.test/meetings/'.$meeting->id;
            $this->assertSame(1, $xpath->query('//a[@href="'.$url.'" and normalize-space(.) = "Certify LMSで確認する"]')->length);
            $this->assertSame(0, $xpath->query('//*[contains(@href, "outside.example.test") or contains(@src, "outside.example.test")]')->length);
            $this->assertStringContainsString($summary, $doc->textContent);
            $this->assertStringContainsString($summary, $mail->getTextBody());
            $this->assertStringContainsString($url, $mail->getTextBody());
            $this->assertStringNotContainsString('面談日時：', $mail->getTextBody());
            $this->assertStringNotContainsString($meeting->student->name, $mail->getTextBody());
            $this->assertStringNotContainsString($meeting->coach->name, $mail->getTextBody());
        }
        foreach ([$meeting->student, $meeting->coach] as $user) {
            $this->assertSame(array_values(array_map(fn ($title) => '【Certify LMS】'.$title, $titles)), $subjectsByRecipient[$user->email]);
        }

        $this->actingAs($meeting->student)->get('/notifications')->assertOk()
            ->assertViewHas('unreadCount', 2)->assertSee('通知 (2 件未読)')
            ->assertSee($summary)->assertDontSee('<b>相談</b>', false);
        Log::shouldNotHaveReceived('warning');
    }

    #[DataProvider('ineligibleParticipants')]
    public function test_participants_are_checked_independently(string $side, string $condition): void
    {
        $meeting = $this->meeting();
        $affected = $meeting->{$side};
        match ($condition) {
            'soft-deleted' => $affected->delete(),
            'wrong-role' => $affected->update(['role' => $side === 'student' ? UserRole::Coach : UserRole::Student]),
            default => $affected->update(['status' => $condition]),
        };

        $this->runReminder();

        $other = $side === 'student' ? $meeting->coach : $meeting->student;
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('notification_mail_claims', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $other->id, 'source_id' => $meeting->id]);
        $this->assertCount(1, $this->messages());
        $this->assertSame($other->email, $this->messages()[0]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public static function ineligibleParticipants(): array
    {
        return [
            'invited student' => ['student', 'invited'],
            'graduated coach' => ['coach', 'graduated'],
            'withdrawn student' => ['student', 'withdrawn'],
            'soft-deleted coach' => ['coach', 'soft-deleted'],
            'student ID with coach role' => ['student', 'wrong-role'],
            'coach ID with student role' => ['coach', 'wrong-role'],
        ];
    }

    public function test_both_ineligible_and_non_reserved_meetings_are_skipped(): void
    {
        $meeting = $this->meeting();
        $meeting->student->update(['status' => UserStatus::Invited]);
        $meeting->coach->update(['role' => UserRole::Admin]);
        $this->meeting(['status' => MeetingStatus::Canceled, 'scheduled_at' => '2026-12-11 16:00:00']);
        $this->meeting(['status' => MeetingStatus::Completed, 'scheduled_at' => '2026-12-11 17:00:00']);

        $this->runReminder();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_mail_claims', 0);
        $this->assertCount(0, $this->messages());
    }

    #[DataProvider('channelFailures')]
    public function test_reexecution_only_completes_missing_channels(bool $databaseFails, bool $mailFails): void
    {
        $meeting = $this->meeting();
        $firstRun = true;
        DB::connection()->beforeExecuting(static function (string $sql) use ($databaseFails, &$firstRun): void {
            if ($firstRun && $databaseFails && str_starts_with($sql, 'insert into `notifications`')) {
                throw new RuntimeException('The test prevents in-app registration.');
            }
        });
        if ($mailFails) {
            config(['app.url' => '/missing-origin']);
        }

        $this->runReminder(expectedFailures: $mailFails ? ['prepare', 'prepare'] : ['runtime', 'runtime']);
        $this->assertDatabaseCount('notifications', $databaseFails ? 0 : 2);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('status', $mailFails ? 'retryable' : 'sent')->count());
        $this->assertCount($mailFails ? 0 : 2, $this->messages());

        $original = DB::table('notifications')->pluck('id')->all();
        $firstRun = false;
        config(['app.url' => 'https://lms.example.test']);
        $this->runReminder();

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_mail_claims', 2);
        $this->assertCount(2, $this->messages());
        foreach ($original as $id) {
            $this->assertDatabaseHas('notifications', ['id' => $id, 'source_id' => $meeting->id]);
        }
    }

    public static function channelFailures(): array
    {
        return [
            'database only' => [true, false],
            'mail only' => [false, true],
            'both' => [true, true],
        ];
    }

    public function test_invalid_sender_records_retryable_claims_and_retries_only_the_missing_mail(): void
    {
        $this->meeting();
        $originalFrom = config('mail.from');
        try {
            config(['mail.from' => ['address' => 'invalid-sender', 'name' => 'Fixture']]);
            Mail::purge('array');
            $this->runReminder(expectedFailures: ['prepare', 'prepare']);

            $originalIds = DB::table('notifications')->orderBy('id')->pluck('id')->all();
            $this->assertCount(2, $originalIds);
            $this->assertCount(0, $this->messages());
            $this->assertSame(2, DB::table('notification_mail_claims')->where('status', 'retryable')->count());
        } finally {
            config(['mail.from' => $originalFrom]);
            Mail::purge('array');
        }

        $this->runReminder();
        $this->assertCount(2, $this->messages());
        $this->assertDatabaseCount('notification_mail_claims', 2);
        $this->assertSame($originalIds, DB::table('notifications')->orderBy('id')->pluck('id')->all());
    }

    public function test_vetoed_recipient_can_retry_and_does_not_block_other_sends(): void
    {
        $meeting = $this->meeting();
        $other = $this->meeting(['scheduled_at' => '2026-12-11 16:00:00']);
        $veto = true;
        $calls = 0;
        Event::listen(MessageSending::class, static function (MessageSending $event) use (&$veto, &$calls, $meeting): ?bool {
            $calls++;

            return $veto && $event->message->getTo()[0]->getAddress() === $meeting->student->email ? false : null;
        });

        $this->runReminder(expectedFailures: ['prepare']);

        $originalIds = DB::table('notifications')->orderBy('id')->pluck('id')->all();
        $this->assertCount(4, $originalIds);
        $this->assertCount(3, $this->messages());
        $this->assertDatabaseHas('notification_mail_claims', ['source_id' => $meeting->id, 'notifiable_id' => $meeting->student_id, 'status' => 'retryable']);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('source_id', $other->id)->count());
        $veto = false;
        $this->runReminder();
        $this->runReminder();

        $this->assertCount(4, $this->messages());
        $this->assertSame(5, $calls);
        $this->assertDatabaseCount('notification_mail_claims', 4);
        $this->assertSame($originalIds, DB::table('notifications')->orderBy('id')->pluck('id')->all());
        $this->assertSame($meeting->student->email, $this->messages()[3]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_mail_accepted_before_a_listener_exception_is_never_resent(): void
    {
        $this->meeting(['topic' => '非公開の相談内容']);
        Log::spy();
        Event::listen(MessageSent::class, static function (): void {
            throw new RuntimeException('非公開の相談内容');
        });

        $this->runReminder();
        $this->runReminder();

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_mail_claims', 2);
        $this->assertCount(2, $this->messages());
        Log::shouldHaveReceived('warning')->twice()->withArgs(
            static fn (string $message, array $context): bool => $context['stage'] === 'mail'
                && array_diff(array_keys($context), ['type', 'source_id', 'recipient_id', 'stage', 'exception']) === []
                && ! str_contains($message, '非公開の相談内容')
        );
    }

    public function test_null_receipt_after_transport_handoff_keeps_claims(): void
    {
        $this->meeting();
        $transport = new class extends ArrayTransport
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                parent::send($message, $envelope);

                return null;
            }
        };
        $mailer = Mail::mailer('array');
        $original = $mailer->getSymfonyTransport();
        $mailer->setSymfonyTransport($transport);
        try {
            $this->runReminder();
            $this->runReminder();

            $this->assertSame($transport, $mailer->getSymfonyTransport());
            $this->assertCount(2, $transport->messages());
            $this->assertDatabaseCount('notifications', 2);
            $this->assertDatabaseCount('notification_mail_claims', 2);
        } finally {
            $mailer->setSymfonyTransport($original);
        }
    }

    public function test_claim_update_failure_is_logged_and_claim_is_retained(): void
    {
        $first = $this->meeting();
        $other = $this->meeting(['scheduled_at' => '2026-12-11 16:00:00']);
        Log::spy();
        config(['app.url' => '/missing-origin']);
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($first): void {
            if (str_starts_with($sql, 'update `notification_mail_claims`') && in_array($first->id, $bindings, true) && in_array('retryable', $bindings, true)) {
                throw new RuntimeException('Claim update failed.');
            }
        });

        $this->runReminder(expectedFailures: ['prepare', 'prepare', 'runtime', 'runtime']);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('status', 'preparing')->count());
        $this->assertCount(0, $this->messages());
        config(['app.url' => 'https://lms.example.test']);
        $this->runReminder(expectedFailures: ['owned', 'owned']);

        $this->assertDatabaseCount('notifications', 4);
        $this->assertDatabaseCount('notification_mail_claims', 4);
        $this->assertCount(2, $this->messages());
        foreach ($this->messages() as $message) {
            $this->assertStringContainsString('/meetings/'.$other->id, $message->getOriginalMessage()->getTextBody());
        }
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context): bool => $context['stage'] === 'mail_claim_update'
                && $context['source_id'] === $first->id
        )->twice();
    }

    public function test_a_different_unique_constraint_failure_is_logged_without_blocking_other_delivery(): void
    {
        $meeting = $this->meeting();
        $another = $this->meeting(['scheduled_at' => '2026-12-11 16:00:00']);
        Log::spy();
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($meeting): void {
            if (str_starts_with($sql, 'insert into `notifications`') && in_array($meeting->student_id, $bindings, true)) {
                $cause = new PDOException;
                $cause->errorInfo = ['23000', 1062, "Duplicate entry 'test' for key 'notifications.PRIMARY'"];
                throw new UniqueConstraintViolationException('mysql', $sql, [], $cause);
            }
        });

        $this->runReminder(expectedFailures: ['constraint']);

        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $meeting->student_id]);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $meeting->coach_id]);
        $this->assertSame(2, DB::table('notifications')->where('source_id', $another->id)->count());
        $this->assertCount(4, $this->messages());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['stage'] === 'database'
                && $context['recipient_id'] === $meeting->student_id
        );
    }

    public function test_failed_hourly_mail_is_retried_after_search_window_before_start(): void
    {
        $meeting = $this->meeting();
        $this->travelTo(Carbon::parse('2026-12-11 14:00:00', 'Asia/Tokyo'));
        config(['app.url' => '/missing-origin']);
        $this->runReminder('one_hour_before', expectedFailures: ['prepare', 'prepare']);
        $this->assertDatabaseHas('notifications', ['source_id' => $meeting->id]);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('status', 'retryable')->count());

        $this->travel(6)->minutes();
        config(['app.url' => 'https://lms.example.test']);
        $this->runReminder('one_hour_before');

        $this->assertDatabaseCount('notifications', 2);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('status', 'sent')->count());
        $this->assertCount(2, $this->messages());
    }

    #[DataProvider('lateChanges')]
    public function test_mail_rechecks_cancellation_withdrawal_and_start_after_claim(string $change): void
    {
        $meeting = $this->meeting();
        $changed = false;
        DB::listen(function (QueryExecuted $query) use ($meeting, $change, &$changed): void {
            if ($changed || ! str_starts_with($query->sql, 'insert into `notification_mail_claims`')
                || ! in_array($meeting->student_id, $query->bindings, true)) {
                return;
            }
            $changed = true;
            match ($change) {
                'cancel' => $meeting->update(['status' => MeetingStatus::Canceled]),
                'withdraw' => $meeting->student->delete(),
                'start' => $this->travelTo($meeting->scheduled_at),
            };
        });

        $this->runReminder();

        $this->assertTrue($changed);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $meeting->student_id, 'source_id' => $meeting->id]);
        $this->assertDatabaseMissing('notification_mail_claims', ['notifiable_id' => $meeting->student_id]);
        $this->assertDatabaseCount('notification_mail_claims', $change === 'withdraw' ? 1 : 0);
        $this->assertCount($change === 'withdraw' ? 1 : 0, $this->messages());
    }

    public static function lateChanges(): array
    {
        return [['cancel'], ['withdraw'], ['start']];
    }

    public function test_withdrawal_after_selection_prevents_registration_for_that_recipient(): void
    {
        $meeting = $this->meeting();
        $withdrawn = false;
        DB::listen(static function (QueryExecuted $query) use ($meeting, &$withdrawn): void {
            if (! $withdrawn && str_contains($query->sql, 'from `meetings`') && str_contains($query->sql, 'limit 100')) {
                $withdrawn = true;
                $meeting->coach->delete();
            }
        });

        $this->runReminder();

        $this->assertTrue($withdrawn);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $meeting->student_id]);
        $this->assertCount(1, $this->messages());
    }

    public function test_cancellation_keeps_sent_reminders_and_the_link_shows_current_status(): void
    {
        $meeting = $this->meeting();
        $this->runReminder();
        $notice = $meeting->student->notifications()->where('type', 'meeting_reminder_eve')->sole();

        Notification::fake();
        $this->actingAs($meeting->student)->post(route('meetings.cancel', $meeting))->assertRedirect(route('meetings.show', $meeting));
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertDatabaseHas('notifications', ['id' => $notice->id, 'source_id' => $meeting->id]);
        $target = route('meetings.show', $meeting);
        $this->post(route('notifications.markAsRead', $notice))->assertRedirect($target);
        $this->get($target)->assertOk()->assertSee('キャンセル日時');

        $this->travelTo(Carbon::parse('2026-12-11 14:00:00', 'Asia/Tokyo'));
        $this->runReminder('one_hour_before');
        $this->assertDatabaseMissing('notifications', ['source_id' => $meeting->id, 'type' => 'meeting_reminder_one_hour_before']);
        $this->assertCount(2, $this->messages());
    }

    private function meeting(array $attributes = []): Meeting
    {
        $this->travelTo(Carbon::parse('2026-12-10 18:00:00', 'Asia/Tokyo'));
        config(['app.url' => 'https://lms.example.test']);

        return Meeting::factory()->create($attributes + ['scheduled_at' => '2026-12-11 15:00:00']);
    }

    private function runReminder(string $window = 'eve', array $expectedFailures = []): void
    {
        $this->artisan('notifications:send-meeting-reminders', ['--window' => $window])->assertSuccessful();
        $failures = QueuedNotificationDeliveryTest::drain('meeting-reminders', retry: true);
        $classifications = array_map(function (Throwable $failure): string {
            $message = $failure->getMessage();
            $this->assertStringStartsWith('Notification job DeliverNotificationJob failed for dispatch ', $message);

            return match (true) {
                str_ends_with($message, 'Notification mail failed before transport.') => 'prepare',
                str_ends_with($message, 'The previous attempt still owns the notification mail.') => 'owned',
                str_contains($message, UniqueConstraintViolationException::class) => 'constraint',
                str_ends_with($message, '(RuntimeException).') => 'runtime',
                default => $message,
            };
        }, $failures);
        $this->assertEqualsCanonicalizing($expectedFailures, $classifications);
    }

    private function messages(): array
    {
        return Mail::getSymfonyTransport()->messages()->all();
    }
}
