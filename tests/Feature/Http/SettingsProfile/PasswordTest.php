<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('validNewPasswords')]
    public function test_password_change_preserves_authentication_and_remember_token(string $password): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'password',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect('/settings/profile?tab=password')
            ->assertSessionHas('success', 'パスワードを変更しました。');

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertSame($user->remember_token, $user->fresh()->remember_token);
    }

    public static function validNewPasswords(): array
    {
        return [
            'eight characters' => ['12345678'],
            '71 bytes' => [str_repeat('a', 71)],
            '72 ASCII bytes' => [str_repeat('a', 72)],
            '72 UTF-8 bytes' => [str_repeat('界', 24)],
            'outer whitespace' => [' secret password '],
            'same password' => ['password'],
        ];
    }

    #[DataProvider('invalidNewPasswords')]
    public function test_rejected_passwords_leave_the_hash_unchanged(string $password, string $message): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->putJson('/settings/password', [
            'current_password' => 'password',
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertUnprocessable()->assertJsonPath('errors.password.0', $message);

        $this->assertSame($user->password, $user->fresh()->password);
    }

    public static function invalidNewPasswords(): array
    {
        return [
            'seven characters' => ['1234567', '新しいパスワードは8文字以上で入力してください。'],
            '73 ASCII bytes' => [str_repeat('a', 73), '新しいパスワードは72バイト以内で入力してください。'],
            '73 UTF-8 bytes' => [str_repeat('界', 24).'x', '新しいパスワードは72バイト以内で入力してください。'],
            'leading NUL' => ["\0password", '新しいパスワードに使用できない文字が含まれています。'],
            'internal NUL' => ["pass\0word", '新しいパスワードに使用できない文字が含まれています。'],
            'trailing NUL' => ["password\0", '新しいパスワードに使用できない文字が含まれています。'],
        ];
    }

    public function test_current_and_confirmation_errors_are_independent_and_secrets_are_not_flashed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'incorrect',
            'password' => 'new-password',
            'password_confirmation' => 'new-password ',
        ])->assertRedirect('/settings/profile?tab=password')
            ->assertSessionHasErrorsIn('updatePassword', [
                'current_password' => '現在のパスワードが正しくありません。',
                'password_confirmation' => '新しいパスワードと確認用パスワードが一致しません。',
            ])->assertSessionMissing('_old_input');

        $this->putJson('/settings/password', [
            'current_password' => ['invalid'],
            'password' => 'new-password',
            'password_confirmation' => ['invalid'],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', '現在のパスワードは文字列で入力してください。')
            ->assertJsonPath('errors.password_confirmation.0', '新しいパスワード（確認）は文字列で入力してください。');

        $this->putJson('/settings/password', ['current_password' => 'password', 'password' => 'new-password'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password_confirmation.0', '新しいパスワード（確認）を入力してください。');

        $this->putJson('/settings/password', [
            'current_password' => "password\0invalid",
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', '現在のパスワードが正しくありません。');

        $this->assertSame($user->password, $user->fresh()->password);
    }

    #[DataProvider('passwordQueries')]
    public function test_password_queries_are_rejected_even_with_a_valid_body(array $query, array $body): void
    {
        $user = User::factory()->create();
        $originalHash = $user->password;
        $this->actingAs($user)->put('/settings/password?'.http_build_query($query), $body)
            ->assertRedirect('/settings/profile?tab=password')
            ->assertSessionHasErrorsIn('updatePassword', [
                '_input' => '許可されていない項目が送信されています。',
            ])
            ->assertSessionHas('error', '許可されていない項目が送信されています。')
            ->assertSessionMissing('_old_input');

        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public static function passwordQueries(): array
    {
        $body = [
            'current_password' => 'password',
            'password' => 'synthetic-body-password',
            'password_confirmation' => 'synthetic-body-password',
        ];

        $cases = [
            'query only' => [$body, []],
            'query fills missing body field' => [
                ['password_confirmation' => $body['password_confirmation']],
                array_diff_key($body, ['password_confirmation' => true]),
            ],
            'same value in URL and body' => [['password' => $body['password']], $body],
        ];

        foreach (array_keys($body) as $field) {
            $cases[$field.' empty'] = [[$field => ''], $body];
            $cases[$field.' array'] = [[$field => ['synthetic-query-value']], $body];
        }

        return $cases;
    }

    public function test_password_json_uses_only_the_body_and_never_echoes_query_secrets(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $request = [
            'current_password' => 'password',
            'password' => 'synthetic-json-password',
            'password_confirmation' => 'synthetic-json-password',
        ];

        $this->putJson('/settings/password?password=synthetic-query-secret', $request)
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => '許可されていない項目が送信されています。',
                'errors' => ['_input' => ['許可されていない項目が送信されています。']],
            ])
            ->assertSessionMissing('_old_input');
        $this->assertSame($user->password, $user->fresh()->password);

        $this->putJson('/settings/password', $request)
            ->assertRedirect('/settings/profile?tab=password')
            ->assertSessionHas('success', 'パスワードを変更しました。');
        $this->assertTrue(Hash::check($request['password'], $user->fresh()->password));
    }

    public function test_a_legacy_long_current_password_can_be_changed_and_login_uses_the_new_password(): void
    {
        $oldPassword = str_repeat('a', 80);
        $newPassword = ' another password ';
        $user = User::factory()->create(['password' => Hash::make($oldPassword)]);

        $this->actingAs($user)->put('/settings/password', [
            'current_password' => $oldPassword,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect();
        $this->post('/login', ['email' => $user->email, 'password' => $oldPassword])->assertSessionHasErrors();
        $this->assertGuest();
        $this->post('/login', ['email' => $user->email, 'password' => $newPassword])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_newer_hash_is_not_overwritten_after_current_password_verification(): void
    {
        $user = User::factory()->create();
        $newerHash = Hash::make('changed-elsewhere');
        $requestedPassword = 'requested-password';
        $connection = DB::connection();
        $outerTransactionLevel = $connection->transactionLevel();
        $this->assertGreaterThan(0, $outerTransactionLevel);

        $interventionPending = true;
        $changed = false;

        $connection->beforeStartingTransaction(function (Connection $connection) use ($user, $newerHash, $outerTransactionLevel, &$interventionPending, &$changed): void {
            if (! $interventionPending) {
                return;
            }

            // Disarm before writing so a nested transaction cannot repeat the intervention.
            $interventionPending = false;
            $this->assertSame($outerTransactionLevel, $connection->transactionLevel());
            $this->assertSame(1, User::query()->whereKey($user->id)->update(['password' => $newerHash]));
            $changed = true;
        });

        try {
            $response = $this->actingAs($user)->put('/settings/password', [
                'current_password' => 'password',
                'password' => $requestedPassword,
                'password_confirmation' => $requestedPassword,
            ]);
        } finally {
            $interventionPending = false;
        }

        $response->assertSessionHasErrorsIn('updatePassword', [
            'current_password' => 'パスワードが変更されています。現在のパスワードを確認して、もう一度入力してください。',
        ]);
        $this->assertTrue($changed);
        $finalHash = $user->fresh()->password;
        $this->assertSame($newerHash, $finalHash);
        $this->assertFalse(Hash::check($requestedPassword, $finalHash));
    }
}
