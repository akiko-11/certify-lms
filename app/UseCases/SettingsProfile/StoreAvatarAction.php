<?php

declare(strict_types=1);

namespace App\UseCases\SettingsProfile;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class StoreAvatarAction
{
    public function __construct(private readonly DestroyAvatarAction $destroyAvatar) {}

    public function __invoke(User $user, UploadedFile $file, string $extension): bool
    {
        $directory = 'avatars/'.$user->getKey();
        $filename = Str::ulid().'.'.$extension;
        $url = '/storage/'.$directory.'/'.$filename;
        $connection = DB::connection();
        $outerLevel = $connection->transactionLevel();
        $updateAttempted = false;
        $previousUrl = null;

        try {
            if (Storage::disk('public')->putFileAs($directory, $file, $filename) === false) {
                throw new RuntimeException('Avatar file was not written.');
            }

            $connection->transaction(function () use ($user, $url, &$updateAttempted, &$previousUrl): void {
                $current = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $previousUrl = $current->avatar_url;

                $updateAttempted = true;
                if (! $current->update(['avatar_url' => $url])) {
                    throw new RuntimeException('Avatar reference was not replaced.');
                }
            });
        } catch (Throwable $exception) {
            $referenced = $updateAttempted ? $this->isReferenced($connection, $outerLevel, $user, $url) : false;

            if ($referenced === false) {
                $this->destroyAvatar->deleteOwnedFile($user, $url);
            }

            if ($referenced !== true) {
                Log::warning(
                    $referenced === null
                        ? 'Could not confirm the avatar reference. The new file was retained.'
                        : 'Failed to store an avatar.',
                    ['user_id' => $user->getKey()],
                );

                if (! $updateAttempted && $exception instanceof ModelNotFoundException) {
                    throw $exception;
                }

                return false;
            }

            Log::warning('Avatar reference confirmed after an update exception.', ['user_id' => $user->getKey()]);
        }

        $connection->afterCommit(fn () => $this->destroyAvatar->deleteOwnedFile($user, $previousUrl));

        return true;
    }

    private function isReferenced(Connection $connection, int $outerLevel, User $user, string $url): ?bool
    {
        try {
            // Do not trust a read from a transaction the failed update may have left open.
            if ($connection->transactionLevel() !== $outerLevel
                || $connection->getPdo()->inTransaction() !== ($outerLevel > 0)) {
                return null;
            }

            return User::on($connection->getName())->withTrashed()->useWritePdo()
                ->whereKey($user->getKey())->lockForUpdate()->value('avatar_url') === $url;
        } catch (Throwable) {
            return null;
        }
    }
}
