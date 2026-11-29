<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AvatarTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('allowedFormats')]
    public function test_upload_accepts_valid_formats_and_same_image_can_be_uploaded_again(string $extension, string $storedExtension): void
    {
        $disk = Storage::fake('public');
        $user = User::factory()->create();
        $this->actingAs($user);
        $image = UploadedFile::fake()->image('avatar.'.$extension)->getContent();

        $this->post('/settings/avatar', ['avatar' => UploadedFile::fake()->createWithContent('upload', $image)])
            ->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHas('success', 'アイコン画像を更新しました。');

        $first = $this->storedPath($user);
        $this->assertStringStartsWith("avatars/{$user->id}/", $first);
        $this->assertStringEndsWith('.'.$storedExtension, $first);
        $this->assertSame($image, $disk->get($first));

        $this->post('/settings/avatar', ['avatar' => UploadedFile::fake()->createWithContent('upload', $image)])
            ->assertSessionHasNoErrors();
        $second = $this->storedPath($user);

        $this->assertNotSame($first, $second);
        $disk->assertMissing($first);
        $this->assertSame($image, $disk->get($second));
    }

    public static function allowedFormats(): array
    {
        return [
            'PNG' => ['png', 'png'],
            'JPEG' => ['jpeg', 'jpg'],
            'WebP' => ['webp', 'webp'],
        ];
    }

    public function test_upload_rejects_bad_types_and_broken_images(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $broken = substr(UploadedFile::fake()->image('avatar.png')->getContent(), 0, 33);

        $cases = [
            [[], 'アイコン画像を選択してください。'],
            [['avatar' => 'not a file'], 'アイコン画像はファイルを指定してください。'],
            [['avatar' => [UploadedFile::fake()->image('avatar.png')]], 'アイコン画像はファイルを指定してください。'],
            [['avatar' => UploadedFile::fake()->image('avatar.gif')], 'アイコン画像はPNG、JPEG、WebP形式で選択してください。'],
            [['avatar' => UploadedFile::fake()->createWithContent('avatar.png', 'not an image')], '有効な画像ファイルを選択してください。'],
            [['avatar' => UploadedFile::fake()->createWithContent('avatar.png', $broken)], '有効な画像ファイルを選択してください。'],
        ];

        foreach ($cases as [$data, $message]) {
            $this->postJson('/settings/avatar', $data)->assertUnprocessable()->assertJsonPath('errors.avatar.0', $message);
        }

        $this->assertNull($user->fresh()->avatar_url);
    }

    public function test_php_upload_failure_keeps_the_profile_tab(): void
    {
        $file = new UploadedFile(__FILE__, 'avatar.png', 'image/png', UPLOAD_ERR_INI_SIZE, true);
        $user = User::factory()->create();

        $this->actingAs($user)->post('/settings/avatar', ['avatar' => $file])
            ->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHasErrors(['avatar' => 'アイコン画像のアップロードに失敗しました。'])
            ->assertSessionMissing('_old_input');
        $this->assertNull($user->fresh()->avatar_url);
    }

    public function test_exact_byte_limit_and_one_byte_over_are_distinguished(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $this->actingAs($user);
        $png = UploadedFile::fake()->image('avatar.png')->getContent();

        $this->post('/settings/avatar', ['avatar' => $this->pngOfSize($png, 2097152)])
            ->assertSessionHas('success', 'アイコン画像を更新しました。');
        $path = $this->storedPath($user);

        $this->postJson('/settings/avatar', ['avatar' => $this->pngOfSize($png, 2097153)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.avatar.0', 'アイコン画像は2MB以内にしてください。');
        $this->assertSame($path, $this->storedPath($user));
    }

    #[DataProvider('storageFailures')]
    public function test_upload_storage_failure_keeps_the_existing_avatar(?string $exceptionMessage): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $write = $disk->shouldReceive('putFileAs')->once();
        if ($exceptionMessage === null) {
            $write->andReturnFalse();
        } else {
            $write->andThrow(new RuntimeException($exceptionMessage));
        }
        $disk->shouldReceive('delete')->once()->andReturnTrue();
        Storage::shouldReceive('disk')->with('public')->andReturn($disk);
        $user = User::factory()->create(['avatar_url' => '/images/demo/avatars/coach.png']);

        $this->actingAs($user)->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')])
            ->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHas('error', 'アイコン画像を更新できませんでした。');
        $this->assertSame('/images/demo/avatars/coach.png', $user->fresh()->avatar_url);
    }

    public static function storageFailures(): array
    {
        return [
            'false result' => [null],
            'exception' => ['Simulated storage failure'],
        ];
    }

    public function test_database_update_failure_cleans_up_new_file_and_preserves_previous_file(): void
    {
        $disk = Storage::fake('public');
        $user = User::factory()->create();
        $oldPath = "avatars/{$user->id}/".Str::ulid().'.png';
        $disk->put($oldPath, 'previous image');
        $user->update(['avatar_url' => '/storage/'.$oldPath]);
        User::updating(static fn (User $updating): bool => ! $updating->isDirty('avatar_url'));

        $this->actingAs($user)->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')])
            ->assertSessionHas('error', 'アイコン画像を更新できませんでした。');
        $this->assertSame($oldPath, $this->storedPath($user));
        $this->assertSame([$oldPath], $disk->allFiles());
    }

    #[DataProvider('avatarReferencesAfterCommitException')]
    public function test_avatar_cleanup_uses_the_reference_after_an_exception_at_commit(string $referenceState): void
    {
        $disk = Storage::fake('public');
        $user = User::factory()->create();
        $other = User::factory()->create();
        $oldPath = "avatars/{$user->id}/".Str::ulid().'.png';
        $otherPath = "avatars/{$other->id}/".Str::ulid().'.png';
        $oldUrl = '/storage/'.$oldPath;
        $disk->put($oldPath, 'old avatar');
        $disk->put($otherPath, 'another user avatar');
        $user->update(['avatar_url' => $oldUrl]);
        $other->update(['avatar_url' => '/storage/'.$otherPath]);
        Log::spy();

        $connection = DB::connection();
        $outerLevel = $connection->transactionLevel();
        $simulated = false;
        $failVerification = false;
        $connection->beforeExecuting(function (string $sql) use (&$failVerification): void {
            if ($failVerification && str_starts_with(strtolower($sql), 'select') && str_contains($sql, 'avatar_url')) {
                $failVerification = false;

                throw new RuntimeException('Simulated failure reading the reference from the writer.');
            }
        });
        $connection->getEventDispatcher()->listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($connection, $outerLevel, $user, $oldUrl, $referenceState, &$simulated, &$failVerification): void {
            if ($simulated || $event->connection !== $connection || $connection->transactionLevel() !== $outerLevel) {
                return;
            }

            // The Action has finished its inner transaction. RefreshDatabase still owns the outer rollback.
            $simulated = true;
            if ($referenceState === 'unreferenced') {
                User::query()->whereKey($user->id)->update(['avatar_url' => $oldUrl]);
            }

            $failVerification = $referenceState === 'unknown';

            throw new RuntimeException('Simulated exception after the Action transaction applied its update.');
        });

        $response = $this->actingAs($user)->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')]);
        $this->assertTrue($simulated);
        $response->assertRedirect('/settings/profile?tab=profile');
        $disk->assertExists($otherPath);
        $this->assertSame('/storage/'.$otherPath, $other->fresh()->avatar_url);

        if ($referenceState === 'referenced') {
            $response->assertSessionHas('success', 'アイコン画像を更新しました。');
            $disk->assertMissing($oldPath);
            $disk->assertExists($this->storedPath($user));

            return;
        }

        $response->assertSessionHas('error', 'アイコン画像を更新できませんでした。');
        $disk->assertExists($oldPath);

        if ($referenceState === 'unknown') {
            $this->assertFalse($failVerification);
            $disk->assertExists($this->storedPath($user));
            Log::shouldHaveReceived('warning')->with('Could not confirm the avatar reference. The new file was retained.', ['user_id' => $user->id])->once();

            return;
        }

        $this->assertSame($oldUrl, $user->fresh()->avatar_url);
        $this->assertEqualsCanonicalizing([$oldPath, $otherPath], $disk->allFiles());
    }

    public static function avatarReferencesAfterCommitException(): array
    {
        return [
            'confirmed reference' => ['referenced'],
            'could not read reference' => ['unknown'],
            'confirmed unreferenced' => ['unreferenced'],
        ];
    }

    public function test_deletion_uses_the_latest_reference_and_shows_zero_as_an_initial(): void
    {
        $disk = Storage::fake('public');
        $user = User::factory()->create(['name' => '0']);
        $this->actingAs($user);
        $this->delete('/settings/avatar')
            ->assertRedirect('/settings/profile?tab=profile')
            ->assertSessionHas('error', '削除するアイコン画像がありません。');

        $this->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')])->assertSessionHasNoErrors();
        $first = $this->storedPath($user);
        $this->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')])->assertSessionHasNoErrors();
        $current = $this->storedPath($user);

        $this->actingAs($user->fresh())->get('/settings/profile')->assertOk()->assertSee('画像を削除する');
        $this->delete('/settings/avatar')->assertSessionHas('success', 'アイコン画像を削除しました。');

        $disk->assertMissing([$first, $current]);
        $this->assertNull($user->fresh()->avatar_url);
        $this->actingAs($user->fresh())->get('/settings/profile')->assertOk()
            ->assertSee('aria-label="0 のアバター"', false)
            ->assertDontSee('画像を削除する');
    }

    public function test_failed_cleanup_does_not_reverse_a_successful_deletion(): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('delete')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('public')->andReturn($disk);
        Log::spy();

        $user = User::factory()->create();
        $user->update(['avatar_url' => "/storage/avatars/{$user->id}/".Str::ulid().'.png']);
        $this->actingAs($user)->delete('/settings/avatar')
            ->assertSessionHas('success', 'アイコン画像を削除しました。');

        $this->assertNull($user->fresh()->avatar_url);
        Log::shouldHaveReceived('warning')->with('Failed to clean up an avatar file.', ['user_id' => $user->id])->once();
    }

    public function test_an_upload_uses_the_avatar_reference_left_by_an_intervening_request(): void
    {
        $disk = Storage::fake('public');
        $user = User::factory()->create();
        $otherPath = "avatars/{$user->id}/".Str::ulid().'.png';
        $disk->put($otherPath, 'image from the intervening request');
        $intervened = false;

        DB::connection()->beforeExecuting(function (string $sql) use ($user, $otherPath, &$intervened): void {
            if (! $intervened && str_contains(strtolower($sql), 'for update')) {
                $intervened = true;
                User::query()->whereKey($user->id)->update(['avatar_url' => '/storage/'.$otherPath]);
            }
        });

        $this->actingAs($user)->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')])
            ->assertSessionHas('success', 'アイコン画像を更新しました。');

        $this->assertTrue($intervened);
        $current = $this->storedPath($user);
        $this->assertNotSame($otherPath, $current);
        $disk->assertMissing($otherPath);
        $disk->assertExists($current);
    }

    public function test_only_an_owned_managed_file_may_be_physically_deleted(): void
    {
        $disk = Storage::fake('public');
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherPath = "avatars/{$otherUser->id}/".Str::ulid().'.png';
        $missingPath = "avatars/{$user->id}/".Str::ulid().'.png';
        $disk->put($otherPath, 'other user image');
        $disk->put('section-images/shared.png', 'shared image');
        $this->actingAs($user);

        foreach ([
            '/storage/'.$otherPath,
            '/storage/'.$missingPath,
            '/images/demo/avatars/coach.png',
            'https://example.test/remote.png',
            "/storage/avatars/{$user->id}/../../section-images/shared.png",
        ] as $url) {
            $user->update(['avatar_url' => $url]);
            $this->delete('/settings/avatar')->assertSessionHas('success', 'アイコン画像を削除しました。');
            $this->assertNull($user->fresh()->avatar_url);
        }

        $disk->assertExists([$otherPath, 'section-images/shared.png']);
    }

    public function test_demo_seed_sets_only_the_first_coachs_avatar_at_creation(): void
    {
        $existing = User::factory()->create(['avatar_url' => '/custom.png']);
        $removed = User::factory()->create(['avatar_url' => null]);

        $this->seed(UserSeeder::class);

        $this->assertDatabaseHas('users', [
            'email' => 'coach@certify-lms.test',
            'avatar_url' => '/images/demo/avatars/coach.png',
        ]);
        $this->assertDatabaseHas('users', ['email' => 'coach2@certify-lms.test', 'avatar_url' => null]);
        $this->assertSame('/custom.png', $existing->fresh()->avatar_url);
        $this->assertNull($removed->fresh()->avatar_url);
        $this->assertSame(IMAGETYPE_PNG, getimagesize(public_path('images/demo/avatars/coach.png'))[2] ?? null);
    }

    private function storedPath(User $user): string
    {
        $url = $user->fresh()->avatar_url;
        $this->assertIsString($url);
        $this->assertStringStartsWith('/storage/', $url);

        return substr($url, strlen('/storage/'));
    }

    private function pngOfSize(string $png, int $size): UploadedFile
    {
        // Add a valid ancillary chunk before IEND so file size is measured in actual bytes.
        $text = "padding\0".str_repeat('a', $size - strlen($png) - 20);
        $chunk = 'tEXt'.$text;
        $content = substr($png, 0, -12).pack('N', strlen($text)).$chunk.pack('N', crc32($chunk)).substr($png, -12);

        $this->assertSame($size, strlen($content));

        return UploadedFile::fake()->createWithContent('avatar.png', $content);
    }
}
