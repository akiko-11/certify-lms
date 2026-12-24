<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Google\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\Support\GoogleCalendarMockHandler;
use Tests\TestCase;

#[Group('external-api')]
#[Group('google-calendar')]
class MeetingGoogleEventSyncTest extends TestCase
{
    use RefreshDatabase;

    private GoogleCalendarMockHandler $http;

    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->http = new GoogleCalendarMockHandler;
        $handler = HandlerStack::create($this->http);
        $handler->push(Middleware::history($this->history));
        $client = new Client;
        $client->setHttpClient(new HttpClient(['handler' => $handler]));
        $this->app->instance(Client::class, $client);
        config(['services.google_calendar' => [
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirect_uri' => 'http://localhost/settings/google-calendar/callback',
        ]]);
    }

    public function test_booking_creates_one_event_with_the_booking_snapshot_after_commit(): void
    {
        [$enrollment, $coach, $slot] = $this->booking();
        $this->connect($coach, 'original-account');
        $this->freeBusy();
        $transactionLevel = DB::transactionLevel();
        $observedTransactionLevel = null;
        $observedAuthorization = null;

        $this->http->append(function (RequestInterface $request) use ($coach, &$observedTransactionLevel, &$observedAuthorization): Response {
            $observedTransactionLevel = DB::transactionLevel();
            $observedAuthorization = $request->getHeaderLine('Authorization');

            // A different account is connected while the request uses the original access token.
            $coach->googleCredential()->update([
                'google_account_id' => 'new-account',
                'access_token' => 'new-token',
            ]);

            return $this->eventResponse($this->jsonResponse($request)['id']);
        });

        $meeting = app(StoreAction::class)($enrollment, $slot, '受講の相談');

        $this->assertSame($transactionLevel, $observedTransactionLevel);
        $this->assertCount(2, $this->history);
        $request = $this->history[1]['request'];
        $event = $this->jsonResponse($request);
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringEndsWith('/calendars/primary/events', $request->getUri()->getPath());
        $this->assertSame('Bearer test-access', $observedAuthorization);
        $this->assertStringContainsString('sendUpdates=none', $request->getUri()->getQuery());
        $this->assertSame($enrollment->user->name.'｜'.$enrollment->certification->name, $event['summary']);
        $this->assertSame("受講の相談\n\n面談URL: ".$meeting->meeting_url_snapshot, $event['description']);
        $this->assertSame($meeting->meeting_url_snapshot, $event['location']);
        $this->assertSame($slot->toRfc3339String(), $event['start']['dateTime']);
        $this->assertSame($slot->copy()->addHour()->toRfc3339String(), $event['end']['dateTime']);
        $this->assertArrayNotHasKey('attendees', $event);
        $this->assertArrayNotHasKey('conferenceData', $event);
        $this->assertDatabaseHas('meeting_google_events', [
            'meeting_id' => $meeting->id,
            'google_account_id' => 'original-account',
            'google_event_id' => $event['id'],
        ]);
    }

    public function test_existing_mapping_and_duplicate_google_id_prevent_a_second_event(): void
    {
        $meeting = Meeting::factory()->reserved()->create(['meeting_url_snapshot' => null]);
        $this->connect($meeting->coach, 'original-account');
        $id = hash('sha256', 'certifylms:meeting:'.$meeting->id.':original-account');
        $this->http->append(
            $this->apiError(409, 'duplicate'),
            $this->eventResponse($id),
        );

        $service = app(GoogleCalendarService::class);
        $service->createMeetingEvent($meeting->id);
        $service->createMeetingEvent($meeting->id);

        $this->assertDatabaseCount('meeting_google_events', 1);
        $this->assertSame($id, $meeting->googleEvents()->sole()->google_event_id);
        $this->assertCount(2, $this->history);
        $event = $this->jsonResponse($this->history[0]['request']);
        $this->assertSame($id, $event['id']);
        $this->assertSame($meeting->topic, $event['description']);
        $this->assertArrayNotHasKey('location', $event);
        $this->assertSame('GET', $this->history[1]['request']->getMethod());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_booking_succeeds_without_an_event_when_unlinked_or_google_fails(bool $linked): void
    {
        [$enrollment, $coach, $slot] = $this->booking();
        if ($linked) {
            $this->connect($coach, 'original-account');
            $this->freeBusy();
            $this->http->append($this->apiError(503, 'backendError'));
        }

        $meeting = app(StoreAction::class)($enrollment, $slot, '相談');

        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($enrollment->user));
        $this->assertDatabaseCount('meeting_google_events', 0);
        $this->assertCount($linked ? 2 : 0, $this->history);
    }

    public function test_rolled_back_booking_does_not_create_an_event(): void
    {
        [$enrollment, $coach, $slot] = $this->booking();
        $this->connect($coach, 'original-account');
        $this->freeBusy();
        DB::beginTransaction();

        try {
            app(StoreAction::class)($enrollment, $slot, '相談');
            $this->assertCount(1, $this->history);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseCount('meetings', 0);
        $this->assertDatabaseCount('meeting_google_events', 0);
        $this->assertCount(1, $this->history);
    }

    #[TestWith(['original-account', 204, null])]
    #[TestWith(['original-account', 410, 'deleted'])]
    #[TestWith(['original-account', 403, 'forbidden'])]
    #[TestWith(['original-account', 404, 'notFound'])]
    #[TestWith(['different-account', null, null])]
    #[TestWith([null, null, null])]
    public function test_cancellation_only_deletes_the_matching_event_after_commit(
        ?string $reconnectedAccount,
        ?int $status,
        ?string $reason,
    ): void {
        $meeting = Meeting::factory()->reserved()->create();
        $meeting->student->update(['max_meetings' => 3]);
        $charge = app(ConsumeQuotaAction::class)($meeting->student, $meeting->id);
        $meeting->update(['meeting_quota_transaction_id' => $charge->id]);
        $coach = $meeting->coach;
        $this->connect($coach, 'original-account')->delete();
        $mapping = $meeting->googleEvents()->create([
            'google_account_id' => 'original-account',
            'google_event_id' => 'existing-google-event',
        ]);
        if ($reconnectedAccount !== null) {
            $this->connect($coach, $reconnectedAccount);
        }
        $transactionLevel = DB::transactionLevel();
        $observedState = null;
        if ($status !== null) {
            $this->http->append(function () use ($status, $reason, $meeting, &$observedState): Response {
                $observedState = [DB::transactionLevel(), $meeting->fresh()->status];

                return $reason === null ? new Response($status) : $this->apiError($status, $reason);
            });
        }

        Log::spy();
        app(CancelAction::class)($meeting, $meeting->student);

        if ($status === 403 || $status === 404) {
            Log::shouldHaveReceived('warning')->withArgs(
                fn (string $message, array $context): bool => $message === 'Googleカレンダーの面談予定を同期できませんでした。'
                    && $context['operation'] === 'delete'
                    && $context['meeting_id'] === $meeting->id,
            )->once();
        } else {
            Log::shouldNotHaveReceived('warning');
        }

        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertDatabaseHas('meeting_quota_transactions', ['related_meeting_id' => $meeting->id, 'type' => 'refunded']);
        $this->assertModelExists($mapping);
        $this->assertCount($status === null ? 0 : 1, $this->history);
        if ($status !== null) {
            $this->assertSame([$transactionLevel, MeetingStatus::Canceled], $observedState);
            $request = $this->history[0]['request'];
            $this->assertSame('DELETE', $request->getMethod());
            $this->assertStringEndsWith('/calendars/primary/events/existing-google-event', $request->getUri()->getPath());
        }
    }

    public function test_booking_dispatches_calendar_creation_once_with_the_reserved_meeting_after_commit(): void
    {
        [$enrollment, $coach, $slot] = $this->booking();
        $this->connect($coach, 'original-account');
        $transactionLevel = DB::transactionLevel();
        $calendar = $this->mock(GoogleCalendarService::class);
        $calendar->shouldReceive('busyPeriods')->once()->withArgs(
            fn (User $user, string $account, Carbon $start, Carbon $end): bool => $user->is($coach)
                && $account === 'original-account' && $start->equalTo($slot) && $end->equalTo($slot->copy()->addHour()),
        )->andReturn(['account_id' => 'original-account', 'periods' => []]);
        $createdMeetingId = null;
        $calendar->shouldReceive('createMeetingEvent')->once()
            ->with(\Mockery::type('string'), 'original-account')
            ->andReturnUsing(function (string $meetingId) use ($transactionLevel, &$createdMeetingId): void {
                $createdMeetingId = $meetingId;
                $this->assertSame($transactionLevel, DB::transactionLevel());
                $this->assertSame(MeetingStatus::Reserved, Meeting::findOrFail($meetingId)->status);
            });

        $meeting = app(StoreAction::class)($enrollment, $slot, '受講の相談');

        $this->assertSame($meeting->id, $createdMeetingId);
        $this->assertSame([], $this->history);
    }

    public function test_cancellation_dispatches_calendar_deletion_once_after_commit(): void
    {
        $meeting = Meeting::factory()->reserved()->create();
        $transactionLevel = DB::transactionLevel();
        $this->mock(GoogleCalendarService::class)->shouldReceive('deleteMeetingEvent')->once()
            ->with($meeting->id)
            ->andReturnUsing(function () use ($transactionLevel, $meeting): void {
                $this->assertSame($transactionLevel, DB::transactionLevel());
                $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
            });

        app(CancelAction::class)($meeting, $meeting->student);

        $this->assertSame([], $this->history);
    }

    public function test_free_busy_uses_the_token_refreshed_for_an_expired_credential(): void
    {
        [, $coach, $slot] = $this->booking();
        $credential = $this->connect($coach, 'original-account');
        $credential->update(['expires_at' => now()->subMinute()]);
        $this->http->append(
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"updated-access","refresh_token":"updated-refresh","expires_in":3600}'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'calendars' => ['primary' => ['busy' => [[
                    'start' => $slot->toRfc3339String(),
                    'end' => $slot->copy()->addHour()->toRfc3339String(),
                ]]]],
            ], JSON_THROW_ON_ERROR)),
        );

        $result = app(GoogleCalendarService::class)->busyPeriods($coach, 'original-account', $slot, $slot->copy()->addHour());

        $this->assertCount(2, $this->history);
        $this->assertRefreshRequest($this->history[0]['request']);
        $freeBusy = $this->history[1]['request'];
        $this->assertSame('POST', $freeBusy->getMethod());
        $this->assertSame('/calendar/v3/freeBusy', $freeBusy->getUri()->getPath());
        // History observes the request before the SDK appends its authorization middleware.
        $this->assertSame('Bearer updated-access', $this->http->getLastRequest()->getHeaderLine('Authorization'));
        $credential->refresh();
        $this->assertSame('updated-access', $credential->access_token);
        $this->assertSame('updated-refresh', $credential->refresh_token);
        $this->assertTrue($credential->expires_at->isFuture());
        $this->assertSame('original-account', $result['account_id']);
        $this->assertCount(1, $result['periods']);
        $this->assertTrue($result['periods'][0]['start']->equalTo($slot));
        $this->assertTrue($result['periods'][0]['end']->equalTo($slot->copy()->addHour()));
    }

    #[TestWith([503, true])]
    #[TestWith([400, false])]
    public function test_failed_refresh_falls_back_to_lms_and_preserves_existing_booking(int $status, bool $preserved): void
    {
        [$enrollment, $coach, $slot] = $this->booking();
        $credential = $this->connect($coach, 'original-account');
        $credential->update(['expires_at' => now()->subMinute()]);
        Meeting::factory()->reserved()->forCoach($coach)->create(['scheduled_at' => $slot]);
        $this->http->append(new Response($status, ['Content-Type' => 'application/json'],
            $preserved ? '{"error":"temporarily_unavailable"}' : '{"error":"invalid_grant"}'));

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($enrollment->certification, $slot);

        $this->assertSame(['09:00'], $slots->map(fn (array $item) => $item['slot_start']->format('H:i'))->all());
        $this->assertCount(1, $this->history);
        $this->assertRefreshRequest($this->history[0]['request']);
        if ($preserved) {
            $this->assertSame('test-access', $credential->fresh()->access_token);
            $this->assertSame('test-refresh', $credential->fresh()->refresh_token);
            $this->assertTrue($credential->fresh()->expires_at->isPast());
        } else {
            $this->assertModelMissing($credential);
        }
    }

    private function assertRefreshRequest(RequestInterface $request): void
    {
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('oauth2.googleapis.com', $request->getUri()->getHost());
        $this->assertSame('/token', $request->getUri()->getPath());
        parse_str((string) $request->getBody(), $body);
        $this->assertSame('refresh_token', $body['grant_type']);
        $this->assertSame('test-refresh', $body['refresh_token']);
    }

    private function booking(): array
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.test/booking']);
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
        ]);
        CoachAvailability::factory()->forCoach($coach)->monday()->timeRange('09:00:00', '11:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        return [$enrollment, $coach, now()->next(Carbon::MONDAY)->setTime(10, 0)];
    }

    private function connect(User $coach, string $accountId): GoogleCredential
    {
        return $coach->googleCredential()->create([
            'google_account_id' => $accountId,
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
    }

    private function freeBusy(): void
    {
        $this->http->append(new Response(200, ['Content-Type' => 'application/json'], '{"calendars":{"primary":{"busy":[]}}}'));
    }

    private function eventResponse(string $id): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => $id], JSON_THROW_ON_ERROR));
    }

    private function apiError(int $status, string $reason): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['code' => $status, 'message' => $reason, 'errors' => [['reason' => $reason]]],
        ], JSON_THROW_ON_ERROR));
    }

    private function jsonResponse(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
