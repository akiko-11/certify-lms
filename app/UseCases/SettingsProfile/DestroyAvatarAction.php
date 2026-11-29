<?php

declare(strict_types=1);

namespace App\UseCases\SettingsProfile;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class DestroyAvatarAction
{
    /**
     * Returns null when there is no avatar, false when the DB update fails, or true on success.
     */
    public function __invoke(User $user): ?bool
    {
        try {
            $previousUrl = DB::transaction(function () use ($user): ?string {
                $current = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $previousUrl = $current->avatar_url;
                if ($previousUrl === null || $previousUrl === '') {
                    return null;
                }

                if (! $current->update(['avatar_url' => null])) {
                    throw new RuntimeException('Avatar reference was not cleared.');
                }

                return $previousUrl;
            });
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (Throwable) {
            Log::warning('Failed to clear the avatar reference.', ['user_id' => $user->getKey()]);

            return false;
        }

        if ($previousUrl === null) {
            return null;
        }

        DB::afterCommit(fn () => $this->deleteOwnedFile($user, $previousUrl));

        return true;
    }

    public function deleteOwnedFile(User $user, ?string $url): void
    {
        $prefix = '/storage/avatars/'.$user->getKey().'/';
        if ($url === null || ! str_starts_with($url, $prefix)) {
            return;
        }

        $filename = substr($url, strlen($prefix));
        if (preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\.(?:png|jpg|webp)\z/', $filename) !== 1) {
            return;
        }

        try {
            // FilesystemAdapter treats a missing local file as a successful deletion.
            if (Storage::disk('public')->delete(substr($url, strlen('/storage/')))) {
                return;
            }
        } catch (Throwable) {
            // The database reference has already been handled by the caller.
        }

        Log::warning('Failed to clean up an avatar file.', ['user_id' => $user->getKey()]);
    }
}
