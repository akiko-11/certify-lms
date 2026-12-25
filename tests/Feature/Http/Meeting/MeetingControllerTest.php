<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MeetingControllerTest extends TestCase
{
    use RefreshDatabase;

    private function attachCoach(Certification $certification, User $coach, User $admin): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }

    public function test_student_index_lists_only_own_meetings(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $own = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $other = Meeting::factory()->reserved()->forCoach($coach)->forStudent($otherStudent)->create([
            'scheduled_at' => now()->addDays(4)->startOfHour(),
        ]);

        $response = $this->actingAs($student)->get(route('meetings.index'));

        $response->assertOk();
        $response->assertViewIs('meeting.index');
        $response->assertViewHas('meetings', fn ($meetings) => $meetings->contains('id', $own->id)
            && ! $meetings->contains('id', $other->id));
    }

    public function test_show_blocks_third_party(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thirdParty = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        $response = $this->actingAs($thirdParty)->get(route('meetings.show', $meeting));

        $response->assertForbidden();
    }

    public function test_show_allows_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        $this->actingAs($student)->get(route('meetings.show', $meeting))->assertOk();
        $this->actingAs($coach)->get(route('meetings.show', $meeting))->assertOk();
    }

    public function test_create_requires_enrollment_ownership(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        $foreignEnrollment = Enrollment::factory()->for($other, 'user')->for($certification)->learning()->create();

        $response = $this->actingAs($student)->get(route('meetings.create', $foreignEnrollment));

        $response->assertForbidden();
    }

    public function test_store_creates_meeting_for_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('meetings', [
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved->value,
        ]);
    }

    public function test_store_rejects_non_zero_minutes(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 30); // 次の月曜 10:30(分が 0 でない=不正)
        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        $response->assertSessionHasErrors('scheduled_at');
        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_cancel_blocks_third_party(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thirdParty = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        $response = $this->actingAs($thirdParty)->post(route('meetings.cancel', $meeting));

        $response->assertForbidden();
        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
    }

    public function test_cancel_allows_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        $response = $this->actingAs($student)->post(route('meetings.cancel', $meeting));

        $response->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }

    public function test_index_as_coach_only_lists_own_meetings(): void
    {
        $coach = User::factory()->coach()->create();
        $otherCoach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $own = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $other = Meeting::factory()->reserved()->forCoach($otherCoach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(4)->startOfHour(),
        ]);

        $response = $this->actingAs($coach)->get(route('coach.meetings.index'));

        $response->assertOk();
        $response->assertViewIs('meeting.coach.index');
        $response->assertViewHas('meetings', fn ($meetings) => $meetings->contains('id', $own->id)
            && ! $meetings->contains('id', $other->id));
    }

    public function test_upsert_memo_only_for_assigned_coach(): void
    {
        $coach = User::factory()->coach()->create();
        $otherCoach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();

        $response = $this->actingAs($otherCoach)->put(route('coach.meetings.memo', $meeting), [
            'body' => '他人のメモを書く試み',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('meeting_memos', ['meeting_id' => $meeting->id]);
    }

    public function test_upsert_memo_succeeds_for_assigned_coach(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();

        $response = $this->actingAs($coach)->put(route('coach.meetings.memo', $meeting), [
            'body' => '初回面談メモ',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('meeting_memos', [
            'meeting_id' => $meeting->id,
            'body' => '初回面談メモ',
        ]);
    }

    public function test_fetch_availability_returns_json_slots(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $date = now()->startOfDay()->next(Carbon::MONDAY)->format('Y-m-d'); // 次の月曜(未来)
        $response = $this->actingAs($student)->getJson(
            route('meetings.availability', $enrollment)."?date={$date}"
        );

        $response->assertOk();
        $response->assertJsonStructure([
            'date',
            'slots' => [
                '*' => ['slot_start', 'slot_end', 'available_coach_count'],
            ],
        ]);
        $this->assertCount(3, $response->json('slots'));
    }

    public function test_graduated_student_cannot_access_create(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $response = $this->actingAs($student)->get(route('meetings.create', $enrollment));

        $response->assertForbidden();
    }

    #[TestWith([0])]
    #[TestWith([30])]
    public function test_store_rebooks_canceled_slot_and_preserves_history(int $canceledSeconds): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $otherStudent = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $canceled = Meeting::factory()->canceled()->forCoach($coach)->forStudent($otherStudent)->create([
            'scheduled_at' => $scheduledAt->copy()->addSeconds($canceledSeconds),
        ]);

        $response = $this->actingAs($student)
            ->from(route('meetings.create', $enrollment))
            ->post(route('meetings.store', $enrollment), [
                'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ]);

        $reserved = Meeting::query()->where('status', MeetingStatus::Reserved->value)->sole();
        $response->assertRedirect(route('meetings.show', $reserved));
        $response->assertSessionHas('success', '面談を予約しました。');
        $this->assertSame($student->id, $reserved->student_id);
        $this->assertSame($coach->id, $reserved->coach_id);
        $this->assertTrue($reserved->scheduled_at->equalTo($scheduledAt));
        $this->assertSame(MeetingStatus::Canceled, $canceled->refresh()->status);
        $this->assertTrue($canceled->scheduled_at->equalTo($scheduledAt->copy()->addSeconds($canceledSeconds)));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'id' => $reserved->meeting_quota_transaction_id,
            'user_id' => $student->id,
            'related_meeting_id' => $reserved->id,
            'type' => MeetingQuotaTransactionType::Consumed->value,
            'amount' => -1,
        ]);
    }

    public function test_store_reports_full_slot_as_conflict_for_json_and_html(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 1]);
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, User::factory()->admin()->create());
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        Meeting::factory()->forCoach($coach)->create(['scheduled_at' => $scheduledAt]);
        $data = ['scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'), 'topic' => '相談したい'];
        $store = route('meetings.store', $enrollment);
        $create = route('meetings.create', $enrollment);
        $message = '指定された時刻には空きコーチがいません。別の時刻をお選びください。';

        $this->actingAs($student)->postJson($store, $data)
            ->assertConflict()->assertJsonPath('message', $message);
        $this->from($create)->post($store, $data)
            ->assertRedirect($create)->assertSessionHas('error', $message);

        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertDatabaseCount('notification_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_mail_claims', 0);
    }

    public function test_store_reports_outside_availability_and_no_assigned_coach_as_unprocessable(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 1]);
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $data = ['scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'), 'topic' => '相談したい'];
        $store = route('meetings.store', $enrollment);
        $message = '指定された時刻は面談可能時間外です。別の時刻をお選びください。';

        $this->actingAs($student)->postJson($store, $data)
            ->assertUnprocessable()->assertJsonPath('message', $message);

        $coach = User::factory()->coach()->inProgress()->create();
        $this->attachCoach($certification, $coach, User::factory()->admin()->create());
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '10:59:00')->create();

        $this->postJson($store, $data)->assertUnprocessable()->assertJsonPath('message', $message);
        $this->assertDatabaseCount('meetings', 0);
    }

    #[TestWith(['transaction beginning', false])]
    #[TestWith(['meeting INSERT', false])]
    #[TestWith(['quota link UPDATE', true])]
    #[TestWith(['dispatch INSERT', false])]
    public function test_store_rejects_a_slot_that_starts_during_booking(string $checkpoint, bool $html): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        [$enrollment, $slot] = $this->bookingForCoaches($coach);
        $student = $enrollment->user;
        $expiredAt = $slot->copy()->addSeconds($checkpoint === 'transaction beginning' ? 0 : 1);
        $clockAdvanced = false;
        $advanceClock = function () use ($expiredAt, &$clockAdvanced): void {
            if (! $clockAdvanced) {
                $clockAdvanced = true;
                $this->travelTo($expiredAt);
            }
        };

        if ($checkpoint === 'transaction beginning') {
            Event::listen(TransactionBeginning::class, $advanceClock);
        } else {
            DB::listen(static function (QueryExecuted $query) use ($checkpoint, $advanceClock): void {
                $prefix = match ($checkpoint) {
                    'meeting INSERT' => 'insert into `meetings` ',
                    'dispatch INSERT' => 'insert into `notification_dispatches` ',
                    default => 'update `meetings` set `meeting_quota_transaction_id`',
                };
                if (str_starts_with($query->sql, $prefix)) {
                    $advanceClock();
                }
            });
        }

        $data = ['scheduled_at' => $slot->format('Y-m-d\TH:i:s'), 'topic' => '相談したい'];
        $store = route('meetings.store', $enrollment);
        $create = route('meetings.create', $enrollment);
        $message = '指定された時刻は面談可能時間外です。別の時刻をお選びください。';
        $this->travelTo($slot->copy()->subSecond());
        try {
            $this->actingAs($student);
            if ($html) {
                $this->from($create)->post($store, $data)
                    ->assertRedirect($create)->assertSessionHas('error', $message);
            } else {
                $this->postJson($store, $data)->assertUnprocessable()->assertJsonPath('message', $message);
            }
            $this->assertTrue($clockAdvanced);
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame(1, app(MeetingQuotaService::class)->remaining($student));
            $this->assertDatabaseCount('notification_dispatches', 0);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_mail_claims', 0);
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        } finally {
            $this->travelBack();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_store_prioritizes_expiry_after_reading_quota_or_occupied_slots(bool $quotaShort): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        [$enrollment, $slot] = $this->bookingForCoaches($coach);
        $student = $enrollment->user;
        if ($quotaShort) {
            $student->update(['max_meetings' => 0]);
        } else {
            Meeting::factory()->forCoach($coach)->create(['scheduled_at' => $slot]);
        }
        $inserts = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$inserts): void {
            if (str_starts_with($sql, 'insert into `meetings` ')) {
                $inserts++;
            }
        });
        $read = $quotaShort
            ? 'select `amount` from `meeting_quota_transactions` '
            : 'select `coach_id` from `meetings` ';
        $clockAdvanced = false;
        DB::listen(function (QueryExecuted $query) use ($read, $slot, &$clockAdvanced): void {
            if (! $clockAdvanced && str_starts_with($query->sql, $read)) {
                $clockAdvanced = true;
                $this->travelTo($slot->copy()->addSecond());
            }
        });

        $this->travelTo($slot->copy()->subSecond());
        try {
            $this->actingAs($student)->postJson(route('meetings.store', $enrollment), [
                'scheduled_at' => $slot->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ])->assertUnprocessable()->assertJsonPath('message', '指定された時刻は面談可能時間外です。別の時刻をお選びください。');

            $this->assertTrue($clockAdvanced);
            $this->assertSame(0, $inserts);
            $this->assertDatabaseCount('meetings', $quotaShort ? 0 : 1);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame($quotaShort ? 0 : 1, app(MeetingQuotaService::class)->remaining($student));
            $this->assertDatabaseCount('notification_dispatches', 0);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_mail_claims', 0);
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        } finally {
            $this->travelBack();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_store_reports_expiry_or_quota_shortage_from_quota_consumption(bool $expires): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        [$enrollment, $slot] = $this->bookingForCoaches($coach);
        $student = $enrollment->user;
        $inserted = false;
        $quotaReadAfterInsert = false;
        DB::listen(function (QueryExecuted $query) use ($student, $slot, $expires, &$inserted, &$quotaReadAfterInsert): void {
            if (str_starts_with($query->sql, 'insert into `meetings` ')) {
                $inserted = true;
                MeetingQuotaTransaction::create([
                    'user_id' => $student->id,
                    'type' => MeetingQuotaTransactionType::Consumed,
                    'amount' => -1,
                    'occurred_at' => now(),
                ]);
            }
            if ($inserted && ! $quotaReadAfterInsert && str_starts_with($query->sql, 'select `amount` from `meeting_quota_transactions` ')) {
                $quotaReadAfterInsert = true;
                if ($expires) {
                    $this->travelTo($slot->copy()->addSecond());
                }
            }
        });

        $this->travelTo($slot->copy()->subSecond());
        try {
            $response = $this->actingAs($student)->postJson(route('meetings.store', $enrollment), [
                'scheduled_at' => $slot->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ]);
            if ($expires) {
                $response->assertUnprocessable()->assertJsonPath('message', '指定された時刻は面談可能時間外です。別の時刻をお選びください。');
            } else {
                $response->assertConflict()->assertJsonPath('message', '面談回数が不足しています。追加面談を購入するか、管理者にお問い合わせください。');
            }

            $this->assertTrue($quotaReadAfterInsert);
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame(1, app(MeetingQuotaService::class)->remaining($student));
            $this->assertDatabaseCount('notification_dispatches', 0);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('notification_mail_claims', 0);
            $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        } finally {
            $this->travelBack();
        }
    }

    #[TestWith([MeetingStatus::Reserved])]
    #[TestWith([MeetingStatus::Completed])]
    public function test_second_precision_occupied_slot_is_hidden_and_conflicts(MeetingStatus $status): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        [$enrollment, $slot] = $this->bookingForCoaches($coach);
        Meeting::factory()->forCoach($coach)->create([
            'scheduled_at' => $slot->copy()->addSeconds(30),
            'status' => $status,
        ]);

        $this->actingAs($enrollment->user)
            ->getJson(route('meetings.availability', [$enrollment, 'date' => $slot->toDateString()]))
            ->assertOk()->assertJsonCount(1, 'slots')
            ->assertJsonPath('slots.0.slot_start', $slot->copy()->subHour()->toIso8601String());

        $this->postJson(route('meetings.store', $enrollment), [
            'scheduled_at' => $slot->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ])->assertConflict()->assertJsonPath('message', '指定された時刻には空きコーチがいません。別の時刻をお選びください。');

        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertDatabaseCount('notification_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_mail_claims', 0);
    }

    public function test_second_precision_booking_excludes_only_the_occupied_coach(): void
    {
        $occupied = User::factory()->coach()->inProgress()->create();
        $available = User::factory()->coach()->inProgress()->create();
        [$enrollment, $slot] = $this->bookingForCoaches($occupied, $available);
        Meeting::factory()->reserved()->forCoach($occupied)->create(['scheduled_at' => $slot->copy()->addSeconds(30)]);
        Meeting::factory()->completed()->forCoach($available)->create(['scheduled_at' => now()->subDay()->startOfHour()]);

        $this->actingAs($enrollment->user)
            ->getJson(route('meetings.availability', [$enrollment, 'date' => $slot->toDateString()]))
            ->assertOk()->assertJsonPath('slots.1.available_coach_count', 1);

        $response = $this->postJson(route('meetings.store', $enrollment), [
            'scheduled_at' => $slot->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);
        $meeting = Meeting::query()->where('student_id', $enrollment->user_id)->sole();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertSame($available->id, $meeting->coach_id);
        $this->assertTrue($meeting->scheduled_at->equalTo($slot));
    }

    /** @return array{Enrollment, Carbon} */
    private function bookingForCoaches(User ...$coaches): array
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 1]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        foreach ($coaches as $coach) {
            $this->attachCoach($certification, $coach, $admin);
            CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();
        }
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        return [$enrollment, now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0)];
    }

    public function test_store_propagates_a_primary_key_collision_without_reselecting(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 1]);
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, User::factory()->admin()->create());
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '11:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $existing = Meeting::factory()->forCoach($coach)->create(['scheduled_at' => $scheduledAt->copy()->subHour()]);
        $inserts = 0;
        Meeting::creating(function (Meeting $attempt) use ($existing, &$inserts): void {
            $inserts++;
            $attempt->id = $existing->id;
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($student)->postJson(route('meetings.store', $enrollment), [
                'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ]);
            $this->fail('Expected the primary-key violation to propagate.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertSame(1062, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString('PRIMARY', $exception->errorInfo[2]);
        }

        $this->assertSame(1, $inserts);
        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertDatabaseCount('notification_dispatches', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_cancel_refunds_meeting_quota(): void
    {
        // Arrange: 予約済(残数消費済)面談 1 件。キャンセルで返却記録が作られることを確認する。
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.cancel', $meeting));

        // Assert: キャンセル成立 + 消費分 1 回が返却記録として作られる
        $response->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
            'amount' => 1,
        ]);
    }

    public function test_cancel_restores_remaining_meeting_quota(): void
    {
        // Arrange：初期面談回数5回の受講生
        $student = User::factory()->student()->inProgress()->create([
            'max_meetings' => 5,
        ]);

        $coach = User::factory()->coach()->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->forStudent($student)
            ->create([
                'scheduled_at' => now()->addDays(3)->startOfHour(),
            ]);

        // 予約時に1回消費済みの状態を再現
        MeetingQuotaTransaction::create([
            'user_id' => $student->id,
            'type' => MeetingQuotaTransactionType::Consumed,
            'amount' => -1,
            'related_meeting_id' => $meeting->id,
            'occurred_at' => now(),
        ]);

        $quotaService = app(MeetingQuotaService::class);

        // キャンセル前：5 - 1 = 4回
        $this->assertSame(4, $quotaService->remaining($student));

        // Act：面談をキャンセル
        $response = $this->actingAs($student)
            ->post(route('meetings.cancel', $meeting));

        // Assert：キャンセル成功
        $response->assertRedirect();

        $this->assertSame(
            MeetingStatus::Canceled,
            $meeting->fresh()->status
        );

        // キャンセル後：5 - 1 + 1 = 5回
        $this->assertSame(
            5,
            $quotaService->remaining($student->fresh())
        );

        // 返却履歴が作成されている
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
            'amount' => 1,
        ]);
    }

    public function test_graduated_student_can_view_own_meeting_but_cannot_join_or_cancel(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create([
            'scheduled_at' => now()->addDay()->startOfHour(),
            'meeting_url_snapshot' => 'https://meet.example.test/reserved-meeting',
        ]);
        MeetingQuotaTransaction::create([
            'user_id' => $student->id,
            'type' => MeetingQuotaTransactionType::Consumed,
            'amount' => -1,
            'related_meeting_id' => $meeting->id,
            'occurred_at' => now(),
        ]);

        $detailUrl = route('meetings.show', $meeting);
        $cancelUrl = route('meetings.cancel', $meeting);
        $this->actingAs($student)->get($detailUrl)->assertOk()
            ->assertSee($meeting->meeting_url_snapshot)
            ->assertSee($cancelUrl);
        $this->actingAs($meeting->coach)->get($detailUrl)->assertOk()
            ->assertSee($meeting->meeting_url_snapshot)
            ->assertSee($cancelUrl);

        $student->update(['status' => UserStatus::Graduated]);
        $this->actingAs($student->refresh())->get($detailUrl)->assertOk()
            ->assertDontSee($meeting->meeting_url_snapshot)
            ->assertDontSee($cancelUrl);

        $quota = app(MeetingQuotaService::class);
        $this->assertSame(4, $quota->remaining($student));
        $this->post($cancelUrl)->assertForbidden();

        $meeting->refresh();
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertNull($meeting->canceled_at);
        $this->assertNull($meeting->canceled_by_user_id);
        $this->assertSame(4, $quota->remaining($student->fresh()));
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
        ]);
    }

    public function test_coach_cancel_refunds_student_meeting_quota(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create([
            'max_meetings' => 5,
        ]);

        $coach = User::factory()->coach()->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forCoach($coach)
            ->forStudent($student)
            ->create([
                'scheduled_at' => now()->addDays(3)->startOfHour(),
            ]);

        // 受講生の面談回数を1回消費済みにする
        MeetingQuotaTransaction::create([
            'user_id' => $student->id,
            'type' => MeetingQuotaTransactionType::Consumed,
            'amount' => -1,
            'related_meeting_id' => $meeting->id,
            'occurred_at' => now(),
        ]);

        // Act：コーチとしてキャンセル
        $response = $this->actingAs($coach)
            ->post(route('meetings.cancel', $meeting));

        // Assert：キャンセル成功
        $response->assertRedirect();

        $this->assertSame(
            MeetingStatus::Canceled,
            $meeting->fresh()->status
        );

        // 受講生に返却されている
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
            'amount' => 1,
        ]);

        // コーチには返却されていない
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'user_id' => $coach->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
        ]);
    }
}
