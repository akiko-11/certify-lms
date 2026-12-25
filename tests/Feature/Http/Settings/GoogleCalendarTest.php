<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Settings;

use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarException;
use App\Services\GoogleCalendarService;
use Google\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\GoogleCalendarMockHandler;
use Tests\TestCase;

class GoogleCalendarTest extends TestCase
{
    use RefreshDatabase;

    private GoogleCalendarMockHandler $http;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google_calendar' => [
            'client_id' => 'google-test-client',
            'client_secret' => 'google-test-secret',
            'redirect_uri' => 'http://localhost/settings/google-calendar/callback',
        ]]);

        $this->http = new GoogleCalendarMockHandler;
        $client = new class extends Client
        {
            public function verifyIdToken($idToken = null): array|false
            {
                return $idToken === 'fixture-id-token' ? ['sub' => 'google-account'] : false;
            }
        };
        $client->setHttpClient(new HttpClient(['handler' => HandlerStack::create($this->http)]));
        $this->app->instance(Client::class, $client);
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_coach_can_connect_and_the_state_cannot_be_reused(): void
    {
        $coach = User::factory()->coach()->create();
        $this->actingAs($coach);
        $this->freezeSecond();

        $response = $this->get(route('settings.google-calendar.redirect'))->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertSame('accounts.google.com', parse_url($url, PHP_URL_HOST));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['access_type']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $query['state']);
        $response->assertSessionHas('google_calendar.authorization', [
            'state' => $query['state'],
            'coach_id' => $coach->id,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        $this->tokenResponse(['refresh_token' => 'fixture-refresh-token']);
        $callback = route('settings.google-calendar.callback', [
            'state' => $query['state'],
            'code' => 'fixture-code',
            'redirect_path' => 'https://example.test',
        ]);

        $this->get($callback)->assertRedirect(route('settings.availability.index'))
            ->assertSessionHas('success', 'Googleカレンダーとの連携が完了しました。');
        $this->assertDatabaseHas('google_credentials', [
            'user_id' => $coach->id,
            'google_account_id' => 'google-account',
            'refresh_token' => 'fixture-refresh-token',
        ]);
        $this->assertTrue($coach->googleCredential()->firstOrFail()->expires_at->equalTo(now()->addHour()));

        $this->get($callback)->assertRedirect(route('settings.availability.index'))
            ->assertSessionHas('error', '連携情報を確認できませんでした。再度お試しください。');
        $this->assertDatabaseCount('google_credentials', 1);
    }

    public function test_non_coaches_cannot_access_google_calendar_routes(): void
    {
        foreach ([User::factory()->student()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->get(route('settings.google-calendar.redirect'))->assertForbidden();
            $this->get(route('settings.google-calendar.callback'))->assertForbidden();
            $this->delete(route('settings.google-calendar.destroy'))->assertForbidden();
        }
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_invalid_expired_or_denied_callbacks_preserve_credentials(): void
    {
        $coach = User::factory()->coach()->create();
        $credential = $this->credential($coach);
        $this->actingAs($coach);

        $this->withState($coach)->get(route('settings.google-calendar.callback', [
            'state' => 'wrong-state', 'code' => 'fixture-code',
        ]))->assertSessionHas('error');
        $this->withState($coach, expiresAt: now()->timestamp)->get(route('settings.google-calendar.callback', [
            'state' => 'fixture-state', 'code' => 'fixture-code',
        ]))->assertSessionHas('error');
        $this->withState($coach)->get(route('settings.google-calendar.callback', [
            'state' => 'fixture-state', 'error' => 'access_denied',
        ]))->assertSessionHas('error', 'Googleカレンダーとの連携がキャンセルされました。')
            ->assertSessionMissing('google_calendar.authorization');

        $this->assertSame('old-access-token', $credential->fresh()->access_token);
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_account_already_connected_to_another_coach_is_rejected(): void
    {
        $owner = User::factory()->coach()->create();
        $this->credential($owner);
        $coach = User::factory()->coach()->create();
        $this->tokenResponse(['refresh_token' => 'fixture-refresh-token']);

        $this->actingAs($coach);
        $this->withState($coach)->get($this->performOAuthCallback())->assertSessionHas('error');
        $this->assertDatabaseCount('google_credentials', 1);
        $this->assertDatabaseMissing('google_credentials', ['user_id' => $coach->id]);
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_reconnect_only_reuses_refresh_token_for_same_account(): void
    {
        $coach = User::factory()->coach()->create();
        $credential = $this->credential($coach, 'other-account');
        $this->actingAs($coach);

        $this->tokenResponse();
        $this->withState($coach)->get($this->performOAuthCallback())->assertSessionHas('error');
        $this->assertSame('other-account', $credential->fresh()->google_account_id);
        $this->assertSame('old-access-token', $credential->fresh()->access_token);

        $credential->update(['google_account_id' => 'google-account']);
        $this->tokenResponse();
        $this->withState($coach)->get($this->performOAuthCallback())->assertSessionHas('success');
        $this->assertSame('old-refresh-token', $credential->fresh()->refresh_token);
        $this->assertSame('fixture-access-token', $credential->fresh()->access_token);
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_disconnect_removes_credentials_even_if_revocation_fails_and_preserves_mapping(): void
    {
        $meeting = Meeting::factory()->create();
        $coach = $meeting->coach;
        $this->credential($coach);

        $event = $meeting->googleEvents()->create([
            'google_account_id' => 'google-account',
            'google_event_id' => 'google-event',
        ]);

        $this->http->append(new Response(503));
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Log transport unavailable.'));

        $response = $this->actingAs($coach)
            ->delete(route('settings.google-calendar.destroy'));

        $response->assertRedirect(route('settings.availability.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('google_credentials', ['user_id' => $coach->id]);
        $this->assertModelExists($event);
        $this->assertModelExists($meeting);
        $this->assertSame('token=old-refresh-token', (string) $this->http->getLastRequest()->getBody());
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_refresh_persists_rotated_token_and_removes_only_revoked_credentials(): void
    {
        $coach = User::factory()->coach()->create();
        $credential = $this->credential($coach);
        $credential->update(['expires_at' => now()->subMinute()]);
        $service = app(GoogleCalendarService::class);

        $this->http->append(new Response(503));
        try {
            $service->calendarFor($coach);
            $this->fail('Temporary refresh failure should be reported.');
        } catch (GoogleCalendarException) {
            $this->assertSame('old-refresh-token', $credential->fresh()->refresh_token);
        }

        $this->tokenResponse(['refresh_token' => 'rotated-refresh-token']);
        $this->assertNotNull($service->calendarFor($coach));
        $this->assertSame('rotated-refresh-token', $credential->fresh()->refresh_token);
        $this->assertSame('fixture-access-token', $credential->fresh()->access_token);
        $this->assertTrue($credential->fresh()->expires_at->isFuture());

        $credential->refresh();
        $credential->update(['expires_at' => now()->subMinute()]);
        $this->http->append(new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant"}'));
        $this->assertNull($service->calendarFor($coach));
        $this->assertModelMissing($credential);
    }

    #[Group('external-api')]
    #[Group('google-calendar')]
    public function test_settings_delegate_calendar_link_and_unlink_operations(): void
    {
        $coach = User::factory()->coach()->create();
        $this->actingAs($coach)->withSession(['fixture-state' => 'session-value']);
        $matchesSession = fn (User $user, Session $session): bool => $user->is($coach)
            && $session->get('fixture-state') === 'session-value';
        $query = ['state' => 'fixture-state', 'code' => 'fixture-code'];
        $authorizationUrl = 'https://accounts.google.com/o/oauth2/auth?state=fixture-state';
        $calendar = $this->mock(GoogleCalendarService::class);
        $calendar->shouldReceive('authorizationUrl')->once()->withArgs($matchesSession)->andReturn($authorizationUrl);
        $calendar->shouldReceive('connect')->once()->withArgs(
            fn (User $user, Session $session, array $parameters): bool => $matchesSession($user, $session) && $parameters === $query,
        );
        $calendar->shouldReceive('disconnect')->once()->withArgs($matchesSession);

        $this->get(route('settings.google-calendar.redirect'))->assertRedirect($authorizationUrl);
        $this->get(route('settings.google-calendar.callback', $query))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('success');
        $this->delete(route('settings.google-calendar.destroy'))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('success');

        $this->assertCount(0, $this->http);
    }

    private function withState(User $coach, ?int $expiresAt = null): self
    {
        return $this->withSession(['google_calendar.authorization' => [
            'state' => 'fixture-state',
            'coach_id' => $coach->id,
            'expires_at' => $expiresAt ?? now()->addMinutes(10)->timestamp,
        ]]);
    }

    private function performOAuthCallback(): string
    {
        return route('settings.google-calendar.callback', ['state' => 'fixture-state', 'code' => 'fixture-code']);
    }

    private function tokenResponse(array $attributes = []): void
    {
        $this->http->append(new Response(200, ['Content-Type' => 'application/json'], json_encode($attributes + [
            'access_token' => 'fixture-access-token',
            'id_token' => 'fixture-id-token',
            'expires_in' => 3600,
        ], JSON_THROW_ON_ERROR)));
    }

    private function credential(User $coach, string $accountId = 'google-account'): GoogleCredential
    {
        return $coach->googleCredential()->create([
            'google_account_id' => $accountId,
            'access_token' => 'old-access-token',
            'refresh_token' => 'old-refresh-token',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
    }
}
