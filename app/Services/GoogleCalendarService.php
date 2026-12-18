<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Calendar\FreeBusyRequest;
use Google\Service\Calendar\FreeBusyRequestItem;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

final class GoogleCalendarService
{
    private const SESSION_KEY = 'google_calendar.authorization';

    private const SCOPES = [
        'openid',
        'https://www.googleapis.com/auth/calendar.freebusy',
        'https://www.googleapis.com/auth/calendar.events.owned',
    ];

    public function __construct(private readonly Client $client) {}

    public function authorizationUrl(User $coach, Session $session): string
    {
        $state = bin2hex(random_bytes(32));
        $client = $this->configuredClient();
        $client->setState($state);
        $client->setAccessType('offline');
        $client->setPrompt('consent select_account');
        $client->setScopes(self::SCOPES);
        $url = $client->createAuthUrl();

        $session->put(self::SESSION_KEY, [
            'state' => $state,
            'coach_id' => $coach->getKey(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return $url;
    }

    public function connect(User $coach, Session $session, array $query): void
    {
        $authorization = $session->get(self::SESSION_KEY);
        $state = $query['state'] ?? null;

        if (! is_array($authorization) || ! is_string($state)
            || ($authorization['coach_id'] ?? null) !== $coach->getKey()
            || ! hash_equals($authorization['state'], $state)) {
            throw new GoogleCalendarException('認可リクエストを確認できませんでした。連携をやり直してください。');
        }

        $session->forget(self::SESSION_KEY);

        if ($authorization['expires_at'] <= now()->timestamp) {
            throw new GoogleCalendarException('認可リクエストの有効期限が切れました。連携をやり直してください。');
        }

        $code = $query['code'] ?? null;
        if (array_key_exists('error', $query) || ! $this->hasValue($code)) {
            throw new GoogleCalendarException('Googleカレンダーの連携は完了しませんでした。');
        }

        $client = $this->configuredClient();
        try {
            $response = $client->fetchAccessTokenWithAuthCode($code);
            $token = $this->accessTokenAttributes($response);
            $identity = $this->hasValue($response['id_token'] ?? null)
                ? $client->verifyIdToken($response['id_token'])
                : false;
        } catch (Throwable) {
            throw new GoogleCalendarException('Googleの認証情報を取得できませんでした。連携をやり直してください。');
        }

        $accountId = $identity['sub'] ?? null;
        if (! $this->hasValue($accountId) || strlen($accountId) > 255) {
            throw new GoogleCalendarException('Googleアカウントを確認できませんでした。');
        }

        if (isset($response['scope']) && (! is_string($response['scope'])
            || array_diff(self::SCOPES, explode(' ', $response['scope'])) !== [])) {
            throw new GoogleCalendarException('Googleカレンダー連携に必要な権限を許可してください。');
        }

        $this->withLockedCredential($coach, function (?GoogleCredential $credential) use ($coach, $response, $token, $accountId): void {
            if (GoogleCredential::query()->where('google_account_id', $accountId)->where('user_id', '!=', $coach->getKey())->exists()) {
                throw new GoogleCalendarException('このGoogleアカウントは別のコーチが連携しています。');
            }

            $refreshToken = $response['refresh_token'] ?? null;
            if (! $this->hasValue($refreshToken)) {
                $refreshToken = $credential?->google_account_id === $accountId ? $credential->refresh_token : null;
            }
            if (! $this->hasValue($refreshToken)) {
                throw new GoogleCalendarException('更新用トークンを取得できませんでした。Googleカレンダー連携をやり直してください。');
            }

            $credential ??= new GoogleCredential;
            $credential->fill($token + [
                'user_id' => $coach->getKey(),
                'google_account_id' => $accountId,
                'refresh_token' => $refreshToken,
                'connected_at' => now(),
            ]);
            if (! $credential->save()) {
                throw new GoogleCalendarException('Googleカレンダーの連携情報を保存できませんでした。');
            }
        });
    }

    public function calendarFor(User $coach): ?Calendar
    {
        return $this->calendarConnection($coach)['calendar'] ?? null;
    }

    /** @return array{calendar: Calendar, account_id: string}|null */
    private function calendarConnection(User $coach): ?array
    {
        $credential = $this->withLockedCredential($coach, function (?GoogleCredential $credential): ?GoogleCredential {
            if ($credential === null || $credential->expires_at->isFuture()) {
                return $credential;
            }

            return $this->refresh($credential);
        });

        if ($credential === null) {
            return null;
        }

        $client = $this->configuredClient();
        $client->setAccessToken([
            'access_token' => $credential->access_token,
            'expires_in' => max(0, $credential->expires_at->timestamp - now()->timestamp),
            'created' => time(),
        ]);

        return [
            'calendar' => new Calendar($client),
            'account_id' => $credential->google_account_id,
        ];
    }

    /** @return array{account_id: string|null, periods: list<array{start: Carbon, end: Carbon}>} */
    public function busyPeriods(User $coach, string $accountId, Carbon $start, Carbon $end): array
    {
        try {
            $connection = $this->calendarConnection($coach);
            if ($connection === null) {
                return ['account_id' => null, 'periods' => []];
            }

            $accountId = $connection['account_id'];

            $request = new FreeBusyRequest([
                'timeMin' => $start->toRfc3339String(),
                'timeMax' => $end->toRfc3339String(),
                'items' => [new FreeBusyRequestItem(['id' => 'primary'])],
            ]);
            // primary may be returned under the calendar's actual ID.
            $calendars = array_values($connection['calendar']->freebusy->query($request)->getCalendars() ?? []);
            if (count($calendars) !== 1 || $calendars[0]->getErrors()) {
                throw new RuntimeException('Google FreeBusy returned no usable calendar.');
            }

            $periods = [];
            foreach ($calendars[0]->getBusy() ?? [] as $period) {
                $busyStart = $period->getStart();
                $busyEnd = $period->getEnd();
                if (! $this->hasValue($busyStart) || ! $this->hasValue($busyEnd)) {
                    throw new RuntimeException('Google FreeBusy returned an incomplete period.');
                }

                $busyStart = Carbon::parse($busyStart);
                $busyEnd = Carbon::parse($busyEnd);
                if ($busyStart->gte($busyEnd)) {
                    throw new RuntimeException('Google FreeBusy returned an invalid period.');
                }

                $periods[] = ['start' => $busyStart, 'end' => $busyEnd];
            }

            return ['account_id' => $accountId, 'periods' => $periods];
        } catch (Throwable $failure) {
            NotificationFailureLog::warning(
                'Googleカレンダーの空き状況を取得できなかったため、LMSの情報で判定します。',
                $failure,
                ['coach_id' => $coach->getKey()],
            );

            return ['account_id' => $accountId, 'periods' => []];
        }
    }

    public function createMeetingEvent(string $meetingId, ?string $expectedAccountId = null): void
    {
        $coachId = null;
        try {
            $meeting = Meeting::query()->find($meetingId);
            if ($meeting === null || $meeting->status !== MeetingStatus::Reserved) {
                return;
            }

            $coachId = $meeting->coach_id;
            $coach = $meeting->coach;
            if ($coach === null || ! $coach->googleCredential()
                ->when($expectedAccountId !== null, fn ($query) => $query->where('google_account_id', $expectedAccountId))
                ->exists()) {
                return;
            }

            $connection = $this->calendarConnection($coach);
            if ($connection === null || ($expectedAccountId !== null && $connection['account_id'] !== $expectedAccountId)) {
                return;
            }

            $accountId = $connection['account_id'];
            $mapping = $meeting->googleEvents();
            if ((clone $mapping)->where('google_account_id', $accountId)->exists()) {
                return;
            }

            $eventId = hash('sha256', 'certifylms:meeting:'.$meetingId.':'.$accountId);
            $events = $connection['calendar']->events;
            try {
                $event = $events->insert('primary', $this->meetingEvent($meeting, $eventId), ['sendUpdates' => 'none']);
            } catch (GoogleServiceException $failure) {
                if ($failure->getCode() !== 409 || ! in_array('duplicate', array_column($failure->getErrors() ?? [], 'reason'), true)) {
                    throw $failure;
                }

                $event = $events->get('primary', $eventId);
            }

            if ($event->getId() !== $eventId || $event->getStatus() === 'cancelled') {
                throw new RuntimeException('Google did not return the expected meeting event.');
            }

            $mapping->firstOrCreate(['google_account_id' => $accountId], ['google_event_id' => $eventId]);

            // A cancellation may have committed while Google was creating the event.
            if ($meeting->fresh()?->status === MeetingStatus::Canceled) {
                $this->deleteMeetingEvent($meetingId);
            }
        } catch (Throwable $failure) {
            $this->logMeetingEventFailure('create', $meetingId, $coachId, $failure);
        }
    }

    public function deleteMeetingEvent(string $meetingId): void
    {
        $coachId = null;
        try {
            $meeting = Meeting::query()->find($meetingId);
            if ($meeting === null || $meeting->status !== MeetingStatus::Canceled) {
                return;
            }

            $coachId = $meeting->coach_id;
            $coach = $meeting->coach;
            $accountId = $coach?->googleCredential()->value('google_account_id');
            if ($accountId === null) {
                return;
            }

            $mapping = $meeting->googleEvents()->where('google_account_id', $accountId)->first();
            if ($mapping === null) {
                return;
            }

            $connection = $this->calendarConnection($coach);
            if ($connection === null || $connection['account_id'] !== $mapping->google_account_id) {
                return;
            }

            try {
                $connection['calendar']->events->delete('primary', $mapping->google_event_id, ['sendUpdates' => 'none']);
            } catch (GoogleServiceException $failure) {
                if ($failure->getCode() !== 410 || ! in_array('deleted', array_column($failure->getErrors() ?? [], 'reason'), true)) {
                    throw $failure;
                }
            }
        } catch (Throwable $failure) {
            $this->logMeetingEventFailure('delete', $meetingId, $coachId, $failure);
        }
    }

    private function meetingEvent(Meeting $meeting, string $eventId): Event
    {
        $url = $meeting->meeting_url_snapshot;
        $description = $meeting->topic;
        if ($this->hasValue($url)) {
            $description .= "\n\n面談URL: ".$url;
        }

        $event = new Event([
            'id' => $eventId,
            'summary' => $meeting->student->name.'｜'.$meeting->enrollment->certification->name,
            'description' => $description,
            'start' => new EventDateTime(['dateTime' => $meeting->scheduled_at->toRfc3339String()]),
            'end' => new EventDateTime(['dateTime' => $meeting->scheduled_at->copy()->addHour()->toRfc3339String()]),
        ]);
        if ($this->hasValue($url)) {
            $event->setLocation($url);
        }

        return $event;
    }

    private function logMeetingEventFailure(string $operation, string $meetingId, ?string $coachId, Throwable $failure): void
    {
        NotificationFailureLog::warning('Googleカレンダーの面談予定を同期できませんでした。', $failure, [
            'operation' => $operation,
            'meeting_id' => $meetingId,
            'coach_id' => $coachId,
        ]);
    }

    public function disconnect(User $coach, Session $session): void
    {
        $session->forget(self::SESSION_KEY);
        $this->withLockedCredential($coach, function (?GoogleCredential $credential) use ($coach): void {
            if ($credential === null) {
                return;
            }

            try {
                if (! $this->configuredClient()->revokeToken($credential->refresh_token)) {
                    throw new RuntimeException('Google did not revoke the calendar authorization.');
                }
            } catch (Throwable $failure) {
                NotificationFailureLog::warning(
                    'Googleカレンダーの認可取り消しに失敗しました。',
                    $failure,
                    ['coach_id' => $coach->getKey()],
                );
            }

            $credential->delete();
        });
    }

    private function refresh(GoogleCredential $credential): ?GoogleCredential
    {
        $client = $this->configuredClient();
        try {
            $response = $client->fetchAccessTokenWithRefreshToken($credential->refresh_token);
        } catch (ClientException $failure) {
            $httpResponse = $failure->getResponse();
            $response = $httpResponse->getStatusCode() === 400
                ? json_decode((string) $httpResponse->getBody(), true)
                : null;
        } catch (Throwable) {
            throw new GoogleCalendarException('Googleの認証情報を一時的に更新できませんでした。');
        }

        if (($response['error'] ?? null) === 'invalid_grant' && ! isset($response['error_subtype'])) {
            $credential->delete();

            return null;
        }

        $attributes = $this->accessTokenAttributes($response);
        if ($this->hasValue($response['refresh_token'] ?? null)) {
            $attributes['refresh_token'] = $response['refresh_token'];
        }

        if (! $credential->update($attributes)) {
            throw new GoogleCalendarException('Googleの認証情報を保存できませんでした。');
        }

        return $credential;
    }

    private function withLockedCredential(User $coach, Closure $operation): mixed
    {
        try {
            return DB::transaction(function () use ($coach, $operation): mixed {
                User::query()->lockForUpdate()->findOrFail($coach->getKey());

                return $operation($coach->googleCredential()->first());
            });
        } catch (UniqueConstraintViolationException) {
            throw new GoogleCalendarException('このGoogleアカウントは別のコーチが連携しています。');
        } catch (GoogleCalendarException $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new GoogleCalendarException('Googleカレンダーの連携情報を処理できませんでした。');
        }
    }

    private function accessTokenAttributes(mixed $response): array
    {
        if (! is_array($response) || isset($response['error']) || ! $this->hasValue($response['access_token'] ?? null)
            || filter_var($response['expires_in'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new GoogleCalendarException('Googleの認証情報を取得できませんでした。');
        }

        return [
            'access_token' => $response['access_token'],
            'expires_at' => now()->addSeconds((int) $response['expires_in']),
        ];
    }

    private function configuredClient(): Client
    {
        $settings = config('services.google_calendar');
        foreach (['client_id', 'client_secret', 'redirect_uri'] as $key) {
            if (! $this->hasValue($settings[$key] ?? null)) {
                throw new GoogleCalendarException('Googleカレンダー連携の設定が完了していません。');
            }
        }

        $client = clone $this->client;
        $client->setClientId($settings['client_id']);
        $client->setClientSecret($settings['client_secret']);
        $client->setRedirectUri($settings['redirect_uri']);
        $client->setLogger(new NullLogger);
        $client->setHttpClient(new HttpClient(array_replace($client->getHttpClient()->getConfig(), [
            'connect_timeout' => 3,
            'timeout' => 8,
        ])));

        return $client;
    }

    private function hasValue(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
