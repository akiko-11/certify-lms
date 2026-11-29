<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_roles_and_graduated_students_can_open_settings(): void
    {
        foreach (['student', 'coach', 'admin', 'graduated'] as $state) {
            $user = User::factory()->{$state}()->create();

            $this->actingAs($user)->get('/settings/profile')
                ->assertOk()
                ->assertViewHas('user', $user)
                ->assertSee('プロフィール情報');
        }
    }

    public function test_every_settings_route_requires_login_and_an_eligible_account(): void
    {
        $routes = [
            ['GET', '/settings/profile'],
            ['PATCH', '/settings/profile'],
            ['POST', '/settings/avatar'],
            ['DELETE', '/settings/avatar'],
            ['PUT', '/settings/password'],
        ];

        foreach ($routes as [$method, $url]) {
            $this->call($method, $url)->assertRedirect('/login');
        }

        foreach (['invited', 'withdrawn'] as $state) {
            $this->actingAs(User::factory()->coach()->{$state}()->create());

            foreach ($routes as [$method, $url]) {
                $this->call($method, $url)->assertForbidden();
            }
        }
    }

    public function test_tab_defaults_and_unregistered_bio_render_safely(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['', '?tab=unknown', '?tab%5B%5D=password'] as $query) {
            $this->get('/settings/profile'.$query)
                ->assertOk()
                ->assertSee('プロフィール情報')
                ->assertSee('maxlength="1000"', false);
        }

        $this->get('/settings/profile?tab=password')->assertOk()->assertSee('現在のパスワード');
    }

    public function test_profile_can_save_duplicate_and_unchanged_names_and_clear_or_omit_bio(): void
    {
        User::factory()->create(['name' => '0']);
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->patch('/settings/profile', [
            'name' => '　0 ',
            'email' => $user->email,
            'bio' => "一行目\n二行目",
        ])->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHas('success', 'プロフィールを更新しました。');
        $this->assertSame('0', $user->fresh()->name);
        $this->assertSame("一行目\n二行目", $user->fresh()->bio);

        $this->patch('/settings/profile', ['name' => '0'])->assertSessionHasNoErrors();
        $this->assertSame("一行目\n二行目", $user->fresh()->bio);

        foreach (['', ' 　 ', null] as $empty) {
            $user->update(['bio' => '登録済み']);
            $this->patch('/settings/profile', ['name' => '0', 'bio' => $empty])->assertSessionHasNoErrors();
            $this->assertNull($user->fresh()->bio);
        }
    }

    public function test_profile_accepts_character_boundaries(): void
    {
        $user = User::factory()->create();
        $name = str_repeat('名', 50);
        $bio = str_repeat('文', 1000);

        $this->actingAs($user)->patch('/settings/profile', compact('name', 'bio'))->assertSessionHasNoErrors();
        $this->assertSame($name, $user->fresh()->name);
        $this->assertSame($bio, $user->fresh()->bio);
    }

    public function test_multiple_errors_are_reported_without_saving_and_only_safe_old_input_is_kept(): void
    {
        $user = User::factory()->create(['bio' => '登録済み']);

        $this->actingAs($user)->patch('/settings/profile', [
            'name' => str_repeat('名', 51),
            'bio' => ['invalid'],
            'email' => ['invalid'],
            'user_id' => User::factory()->create()->id,
            'role' => null,
            'status' => '',
            'password' => 'secret',
            '_error_bag' => 'updatePassword',
        ])->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHasErrors([
                'name' => '氏名は50文字以内で入力してください。',
                'bio' => '自己紹介は文字列で入力してください。',
                'email' => 'メールアドレスは変更できません。',
            ])->assertSessionHas('error')
            ->assertSessionHas('_old_input', ['name' => str_repeat('名', 51)]);

        $this->assertSame($user->name, $user->fresh()->name);
        $this->assertSame('登録済み', $user->fresh()->bio);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_invalid_profile_json_has_exact_field_messages(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->patchJson('/settings/profile', [
            'name' => '　 ',
            'bio' => str_repeat('文', 1001),
            'email' => 'different@example.test',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', '氏名を入力してください。')
            ->assertJsonPath('errors.bio.0', '自己紹介は1000文字以内で入力してください。')
            ->assertJsonPath('errors.email.0', 'メールアドレスは変更できません。');

        $this->patchJson('/settings/profile', ['name' => ['invalid']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', '氏名は文字列で入力してください。');
        $this->assertSame($user->name, $user->fresh()->name);
    }

    #[DataProvider('invalidUtf8Fields')]
    public function test_malformed_utf8_form_fields_are_rejected_without_flashing_the_bytes(string $field, string $message): void
    {
        $original = ['name' => '元の氏名', 'bio' => '元の自己紹介', 'meeting_url' => 'https://example.test/old'];
        $user = User::factory()->coach()->create($original);
        $valid = ['name' => '　新しい氏名 🚀 ', 'bio' => "一行目\n二行目", 'meeting_url' => 'https://example.test/new'];
        $payload = array_replace($valid, [$field => $valid[$field]."\xC3\x28"]);
        $body = http_build_query($payload);
        parse_str($body, $formData);
        $expectedOld = array_diff_key(array_replace($valid, ['name' => '新しい氏名 🚀']), [$field => true]);

        $this->actingAs($user)->call('PATCH', '/settings/profile', $formData, [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $body)->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHasErrors([$field => $message])
            ->assertSessionHas('_old_input', $expectedOld);

        $this->assertDatabaseHas('users', ['id' => $user->id] + $original);
        $this->get('/settings/profile?tab=profile')->assertOk()->assertSee($message);
        $this->patch('/settings/profile', $valid)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $user->id] + array_replace($valid, ['name' => '新しい氏名 🚀']));
    }

    public static function invalidUtf8Fields(): array
    {
        return [
            'name' => ['name', '氏名は文字列で入力してください。'],
            'bio' => ['bio', '自己紹介は文字列で入力してください。'],
            'meeting URL' => ['meeting_url', '固定面談URLは文字列で入力してください。'],
        ];
    }

    public function test_email_must_match_without_normalizing_the_submitted_value(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/settings/profile', [
            '_method' => 'PATCH',
            'name' => '変更',
            'email' => ' '.$user->email,
        ])->assertSessionHasErrors(['email' => 'メールアドレスは変更できません。']);
        $this->assertSame($user->name, $user->fresh()->name);
    }

    public function test_validation_state_does_not_carry_over_to_another_form(): void
    {
        $this->actingAs(User::factory()->create());
        $this->put('/settings/password', [])->assertSessionHasErrorsIn('updatePassword', ['current_password']);
        $this->patch('/settings/profile', ['name' => str_repeat('名', 51)])->assertSessionHasErrors('name');

        $this->assertEmpty(session('errors')->getBag('updatePassword')->all());
        $this->post('/settings/avatar', [])->assertSessionHasErrors('avatar')->assertSessionMissing('_old_input');
        $this->assertFalse(session('errors')->has('name'));
    }

    public function test_each_forbidden_key_is_rejected_even_with_a_null_value(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach (['user_id', 'role', 'status', 'password'] as $key) {
            $this->patchJson('/settings/profile', ['name' => '変更', $key => null])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('_input');
        }

        $this->assertSame($user->name, $user->fresh()->name);
    }

    public function test_non_coaches_cannot_send_a_meeting_url_key(): void
    {
        foreach (['student', 'admin'] as $role) {
            $user = User::factory()->{$role}()->create();
            $this->actingAs($user);

            foreach ([null, '', [], 'https://example.test/room'] as $value) {
                $this->patchJson('/settings/profile', ['name' => '変更', 'meeting_url' => $value])->assertForbidden();
            }

            $this->assertSame($user->name, $user->fresh()->name);
        }
    }

    #[DataProvider('invalidMeetingUrls')]
    public function test_coach_meeting_url_validation(mixed $url, string $message): void
    {
        $coach = User::factory()->coach()->create();
        $this->actingAs($coach)->patchJson('/settings/profile', ['name' => '変更', 'meeting_url' => $url])
            ->assertUnprocessable()->assertJsonPath('errors.meeting_url.0', $message);
        $this->assertNull($coach->fresh()->meeting_url);
    }

    public static function invalidMeetingUrls(): array
    {
        return [
            'empty' => ['', '固定面談URLを入力してください。'],
            'array' => [['invalid'], '固定面談URLは文字列で入力してください。'],
            'invalid' => ['https://', '固定面談URLは正しいURL形式で入力してください。'],
            'http' => ['http://example.test/room', '固定面談URLはHTTPS形式で入力してください。'],
            'too long' => ['https://example.test/'.str_repeat('a', 480), '固定面談URLは500文字以内で入力してください。'],
        ];
    }

    public function test_reservations_keep_their_snapshot_and_new_reservations_use_the_updated_url(): void
    {
        $oldUrl = 'https://example.test/old';
        $newUrl = 'https://example.test/'.str_repeat('a', 479);
        $coach = User::factory()->coach()->create(['meeting_url' => $oldUrl]);
        $admin = User::factory()->admin()->create();
        $student = User::factory()->create(['max_meetings' => 3]);
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $existing = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'enrollment_id' => $enrollment->id,
            'scheduled_at' => now()->addDay()->startOfHour(),
            'meeting_url_snapshot' => $oldUrl,
        ]);
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->addWeek()->setTime(10, 0);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        $this->actingAs($coach)->patch('/settings/profile', ['name' => $coach->name, 'meeting_url' => $newUrl])
            ->assertSessionHasNoErrors();
        $this->assertSame($newUrl, $coach->fresh()->meeting_url);
        $this->assertSame($oldUrl, $existing->fresh()->meeting_url_snapshot);

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ])->assertRedirect()->assertSessionHas('success', '面談を予約しました。');
        $this->assertDatabaseHas('meetings', [
            'enrollment_id' => $enrollment->id,
            'coach_id' => $coach->id,
            'meeting_url_snapshot' => $newUrl,
        ]);
    }

    public function test_legacy_fortify_profile_route_cannot_change_email(): void
    {
        $user = User::factory()->create();

        $this->assertFalse(Route::has('user-profile-information.update'));
        $this->actingAs($user)->put('/user/profile-information', [
            'name' => $user->name,
            'email' => 'different@example.test',
        ])->assertNotFound();
        $this->assertSame($user->email, $user->fresh()->email);
    }
}
