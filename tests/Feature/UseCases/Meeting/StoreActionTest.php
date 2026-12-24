<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\StoreAction;
use Carbon\Carbon;
use Google\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\Support\GoogleCalendarMockHandler;
use Tests\TestCase;

class StoreActionTest extends TestCase
{
    use RefreshDatabase;

    private function prepareReservation(int $maxMeetings = 3): array
    {
        $student = User::factory()->student()->inProgress()->create([
            'max_meetings' => $maxMeetings,
        ]);

        $admin = User::factory()->admin()->create();

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);

        $certification = Certification::factory()->published()->create();

        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);

        CoachAvailability::factory()
            ->forCoach($coach)
            ->onDay(1)
            ->timeRange('09:00:00', '18:00:00')
            ->create();

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->for($certification)
            ->learning()
            ->create();

        $scheduledAt = now()
            ->startOfDay()
            ->next(Carbon::MONDAY)
            ->setTime(10, 0);

        return [$enrollment, $student, $coach, $scheduledAt];
    }

    public function test_creates_meeting_and_consumes_quota(): void
    {
        // Arrange
        [$enrollment, $student, $coach, $scheduledAt] =
            $this->prepareReservation();

        $quotaService = app(MeetingQuotaService::class);

        $this->assertSame(3, $quotaService->remaining($student));

        // Act
        $meeting = app(StoreAction::class)(
            $enrollment,
            $scheduledAt,
            '相談したい',
        );

        // Assert
        $this->assertSame($enrollment->id, $meeting->enrollment_id);
        $this->assertSame($student->id, $meeting->student_id);
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);

        $this->assertTrue(
            $meeting->scheduled_at->equalTo($scheduledAt),
        );

        $this->assertSame('相談したい', $meeting->topic);

        $this->assertSame(
            $coach->meeting_url,
            $meeting->meeting_url_snapshot,
        );

        $this->assertNotNull(
            $meeting->meeting_quota_transaction_id,
        );

        $this->assertDatabaseHas('meetings', [
            'id' => $meeting->id,
            'status' => MeetingStatus::Reserved->value,
        ]);

        $this->assertDatabaseHas('meeting_quota_transactions', [
            'id' => $meeting->meeting_quota_transaction_id,
            'user_id' => $student->id,
            'type' => 'consumed',
            'amount' => -1,
            'related_meeting_id' => $meeting->id,
        ]);

        $this->assertSame(2, $quotaService->remaining($student));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_booking_rechecks_google_after_displaying_an_available_slot(bool $switchAccount): void
    {
        [$enrollment, $student, $coach, $scheduledAt] = $this->prepareReservation();
        $coach->googleCredential()->create([
            'google_account_id' => 'booking-test-account',
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);

        $transactionLevel = DB::transactionLevel();
        $history = [];
        $observedTransactionLevels = [];
        $observedAuthorization = [];
        $free = new Response(200, ['Content-Type' => 'application/json'], '{"calendars":{"primary":{"busy":[]}}}');
        $responses = [$free];
        if ($switchAccount) {
            $responses[] = function (RequestInterface $request) use ($coach, $free, &$observedTransactionLevels, &$observedAuthorization): Response {
                $observedTransactionLevels[] = DB::transactionLevel();
                $observedAuthorization[] = $request->getHeaderLine('Authorization');
                $coach->googleCredential()->update([
                    'google_account_id' => 'replacement-account',
                    'access_token' => 'replacement-access',
                ]);

                return $free;
            };
        }

        $responses[] = function (RequestInterface $request) use ($scheduledAt, &$observedTransactionLevels, &$observedAuthorization): Response {
            $observedTransactionLevels[] = DB::transactionLevel();
            $observedAuthorization[] = $request->getHeaderLine('Authorization');

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'calendars' => ['primary' => ['busy' => [[
                    'start' => $scheduledAt->copy()->addMinutes(5)->toRfc3339String(),
                    'end' => $scheduledAt->copy()->addMinutes(15)->toRfc3339String(),
                ]]]],
            ], JSON_THROW_ON_ERROR));
        };
        $handler = HandlerStack::create(new GoogleCalendarMockHandler($responses));
        $handler->push(Middleware::history($history));
        $client = new Client;
        $client->setHttpClient(new HttpClient(['handler' => $handler]));
        $this->app->instance(Client::class, $client);
        config(['services.google_calendar' => [
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirect_uri' => 'http://localhost/settings/google-calendar/callback',
        ]]);

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($enrollment->certification, $scheduledAt);
        $this->assertNotNull($slots->firstWhere('slot_start', $scheduledAt));

        try {
            app(StoreAction::class)($enrollment, $scheduledAt, '相談したい');
            $this->fail('An occupied Google calendar should prevent the booking.');
        } catch (MeetingNoAvailableCoachException $failure) {
            $this->assertSame(409, $failure->getStatusCode());
        }

        $this->assertCount($switchAccount ? 3 : 2, $history);
        $this->assertSame(array_fill(0, $switchAccount ? 2 : 1, $transactionLevel), $observedTransactionLevels);
        $this->assertSame(
            $switchAccount ? ['Bearer test-access', 'Bearer replacement-access'] : ['Bearer test-access'],
            $observedAuthorization,
        );
        $lastRequest = $history[array_key_last($history)]['request'];
        $request = json_decode((string) $lastRequest->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue(Carbon::parse($request['timeMin'])->equalTo($scheduledAt));
        $this->assertTrue(Carbon::parse($request['timeMax'])->equalTo($scheduledAt->copy()->addHour()));
        $this->assertDatabaseCount('meetings', 0);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
    }

    public function test_rejects_reservation_when_quota_is_insufficient(): void
    {
        // Arrange
        [$enrollment, $student, , $scheduledAt] =
            $this->prepareReservation(0);

        $this->expectException(
            InsufficientMeetingQuotaException::class,
        );

        // Act
        try {
            app(StoreAction::class)(
                $enrollment,
                $scheduledAt,
                '相談したい',
            );
        } finally {
            // Assert
            $this->assertDatabaseMissing('meetings', [
                'enrollment_id' => $enrollment->id,
            ]);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'user_id' => $student->id,
                'type' => 'consumed',
            ]);

            $this->assertSame(
                0,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }

    public function test_rejects_reservation_outside_availability(): void
    {
        // Arrange
        [$enrollment, $student, , $scheduledAt] =
            $this->prepareReservation();

        $scheduledAt->setTime(20, 0);

        $this->expectException(
            MeetingOutOfAvailabilityException::class,
        );

        // Act
        try {
            app(StoreAction::class)(
                $enrollment,
                $scheduledAt,
                '相談したい',
            );
        } finally {
            // Assert
            $this->assertDatabaseMissing('meetings', [
                'enrollment_id' => $enrollment->id,
            ]);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'user_id' => $student->id,
                'type' => 'consumed',
            ]);

            $this->assertSame(
                3,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }

    public function test_rolls_back_reservation_when_quota_consumption_fails(): void
    {
        // Arrange
        [$enrollment, $student, , $scheduledAt] =
            $this->prepareReservation();

        MeetingQuotaTransaction::created(
            function (MeetingQuotaTransaction $transaction) use ($student): void {
                if (
                    $transaction->user_id === $student->id
                    && $transaction->type === MeetingQuotaTransactionType::Consumed
                ) {
                    throw new RuntimeException('消費処理の失敗');
                }
            },
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('消費処理の失敗');

        // Act
        try {
            app(StoreAction::class)(
                $enrollment,
                $scheduledAt,
                '相談したい',
            );
        } finally {
            // Assert
            $this->assertDatabaseMissing('meetings', [
                'enrollment_id' => $enrollment->id,
            ]);

            $this->assertDatabaseMissing('meeting_quota_transactions', [
                'user_id' => $student->id,
                'type' => 'consumed',
            ]);

            $this->assertSame(
                3,
                app(MeetingQuotaService::class)->remaining($student),
            );
        }
    }
}
