<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Jobs\DeliverNotificationJob;
use App\Models\Meeting;
use App\UseCases\Meeting\SendMeetingRemindersAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class QueuedMeetingReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_enqueues_each_participant_without_sending(): void
    {
        Queue::fake();
        $this->travelTo(now()->setTime(14, 0));
        Meeting::factory()->create(['scheduled_at' => now()->addHour()]);

        $this->assertSame(1, app(SendMeetingRemindersAction::class)(NotificationType::MeetingReminderOneHourBefore));

        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushedOn('meeting-reminders', DeliverNotificationJob::class);
        Queue::assertPushed(DeliverNotificationJob::class, 2);
    }

    #[DataProvider('delayCases')]
    public function test_worker_checks_deadline_and_meeting_state_after_enqueue(
        NotificationType $type,
        string $workAt,
        ?MeetingStatus $status,
        bool $send,
    ): void {
        $this->travelTo(Carbon::parse('2026-12-10 18:00:00', 'Asia/Tokyo'));
        $meeting = Meeting::factory()->create([
            'scheduled_at' => $type === NotificationType::MeetingReminderEve ? '2026-12-11 10:00:00' : '2026-12-10 19:00:00',
        ]);
        $this->assertSame(1, app(SendMeetingRemindersAction::class)($type));
        $this->assertDatabaseCount('jobs', 2);
        $this->travelTo(Carbon::parse($workAt, 'Asia/Tokyo'));
        if ($status !== null) {
            $meeting->update(['status' => $status]);
        }

        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));
        $this->assertDatabaseCount('notifications', $send ? 2 : 0);
        $this->assertDatabaseCount('notification_mail_claims', $send ? 2 : 0);
        $messages = Mail::getSymfonyTransport()->messages();
        $this->assertCount($send ? 2 : 0, $messages);
        if ($send && $type === NotificationType::MeetingReminderEve) {
            foreach ($messages as $message) {
                $mail = $message->getOriginalMessage();
                $this->assertSame('【Certify LMS】前日リマインド: 12月11日(金) 10:00', $mail->getSubject());
                $this->assertStringNotContainsString('明日', $mail->getTextBody());
            }
        }
    }

    #[TestWith(['one_hour_before', '2026-12-10 19:00:00'])]
    #[TestWith(['eve', '2026-12-11 10:00:00'])]
    public function test_deadline_is_rechecked_after_sending_claim_update(string $window, string $deadline): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 18:00:00', 'Asia/Tokyo'));
        Meeting::factory()->create(['scheduled_at' => $deadline]);
        $this->artisan('notifications:send-meeting-reminders', ['--window' => $window])->assertSuccessful();
        $crossed = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$crossed, $deadline): void {
            if (! $crossed && str_starts_with($sql, 'update `notification_mail_claims`') && in_array('sending', $bindings, true)) {
                $crossed = true;
                $this->travelTo(Carbon::parse($deadline, 'Asia/Tokyo'));
            }
        });
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('meeting-reminders'));
        $this->assertTrue($crossed);
        $this->assertDatabaseCount('notification_mail_claims', 0);
        $this->assertCount(0, Mail::getSymfonyTransport()->messages());
    }

    public function test_scheduler_reports_failed_registration_and_keeps_other_requests(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 18:00:00', 'Asia/Tokyo'));
        $bad = Meeting::factory()->create(['scheduled_at' => now()->addHour()]);
        $good = Meeting::factory()->create(['scheduled_at' => now()->addHour()]);
        $fail = true;
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($bad, &$fail): void {
            if ($fail && str_starts_with($sql, 'insert into `notification_dispatches`') && in_array($bad->id, $bindings, true)) {
                throw new \RuntimeException('Injected request write failure');
            }
        });
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'one_hour_before'])->assertExitCode(1);
        $this->assertDatabaseMissing('notification_dispatches', ['source_id' => $bad->id]);
        $this->assertDatabaseHas('notification_dispatches', ['source_id' => $good->id]);
        $fail = false;
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'one_hour_before'])->assertSuccessful();
        $this->assertDatabaseCount('notification_dispatches', 4);
        $this->assertDatabaseCount('jobs', 4);
    }

    public static function delayCases(): array
    {
        $eve = NotificationType::MeetingReminderEve;
        $hour = NotificationType::MeetingReminderOneHourBefore;

        return [
            'hourly before start' => [$hour, '2026-12-10 18:59:59', null, true],
            'hourly at start' => [$hour, '2026-12-10 19:00:00', null, false],
            'eve before midnight' => [$eve, '2026-12-10 23:59:59', null, true],
            'eve at midnight' => [$eve, '2026-12-11 00:00:00', null, true],
            'eve immediately before start' => [$eve, '2026-12-11 09:59:59', null, true],
            'eve at start' => [$eve, '2026-12-11 10:00:00', null, false],
            'eve after start' => [$eve, '2026-12-11 10:00:01', null, false],
            'hourly after start' => [$hour, '2026-12-10 19:00:01', null, false],
            'eve canceled on meeting day' => [$eve, '2026-12-11 09:00:00', MeetingStatus::Canceled, false],
            'eve completed on meeting day' => [$eve, '2026-12-11 09:00:00', MeetingStatus::Completed, false],
            'canceled' => [$hour, '2026-12-10 18:01:00', MeetingStatus::Canceled, false],
            'completed' => [$hour, '2026-12-10 18:01:00', MeetingStatus::Completed, false],
        ];
    }
}
