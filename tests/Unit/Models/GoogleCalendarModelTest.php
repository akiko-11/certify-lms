<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GoogleCalendarModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_credential_relationship_dates_and_token_visibility(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $credential = $user->googleCredential()->create($this->credentialAttributes('google-account'));

        $this->assertTrue($user->fresh()->googleCredential->is($credential));
        $this->assertTrue($credential->user->is($user));
        $this->assertTrue($credential->fresh()->expires_at->equalTo(now()->addHour()->startOfSecond()));
        $this->assertTrue($credential->fresh()->connected_at->equalTo(now()->startOfSecond()));
        $this->assertArrayNotHasKey('access_token', $credential->toArray());
        $this->assertArrayNotHasKey('refresh_token', $credential->toArray());

        DB::table('users')->where('id', $user->id)->delete();
        $this->assertModelMissing($credential);
    }

    public function test_user_and_google_account_are_individually_unique(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $user->googleCredential()->create($this->credentialAttributes('account-one'));

        $this->assertDuplicate(fn () => $user->googleCredential()->create($this->credentialAttributes('account-two')));
        $this->assertDuplicate(fn () => $otherUser->googleCredential()->create($this->credentialAttributes('account-one')));
    }

    public function test_event_mapping_survives_disconnect_and_is_deleted_with_its_meeting(): void
    {
        $meeting = Meeting::factory()->create();
        $credential = $meeting->coach->googleCredential()->create($this->credentialAttributes('account-one'));
        $event = $meeting->googleEvents()->create(['google_account_id' => 'account-one', 'google_event_id' => 'event-one']);

        $this->assertTrue($event->meeting->is($meeting));
        $this->assertTrue($meeting->fresh()->googleEvents->sole()->is($event));
        $credential->delete();
        $this->assertModelExists($event);

        $meeting->delete();
        $this->assertModelMissing($event);
    }

    public function test_event_mapping_enforces_both_composite_keys(): void
    {
        $meeting = Meeting::factory()->create();
        $otherMeeting = Meeting::factory()->create();
        $meeting->googleEvents()->create(['google_account_id' => 'account-one', 'google_event_id' => 'event-one']);

        $this->assertDuplicate(fn () => $meeting->googleEvents()->create(['google_account_id' => 'account-one', 'google_event_id' => 'event-two']));
        $this->assertDuplicate(fn () => $otherMeeting->googleEvents()->create(['google_account_id' => 'account-one', 'google_event_id' => 'event-one']));

        $event = $meeting->googleEvents()->create(['google_account_id' => 'account-two', 'google_event_id' => 'event-one']);
        $this->assertModelExists($event);
    }

    private function credentialAttributes(string $account): array
    {
        return [
            'google_account_id' => $account,
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_at' => now()->addHour()->startOfSecond(),
            'connected_at' => now()->startOfSecond(),
        ];
    }

    private function assertDuplicate(callable $insert): void
    {
        try {
            $insert();
            $this->fail('Expected the database to reject a duplicate key.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertSame(1062, $exception->errorInfo[1]);
        }
    }
}
