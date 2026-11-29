<?php

declare(strict_types=1);

namespace App\UseCases\SettingsProfile;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class UpdatePasswordAction
{
    public function __invoke(User $user, string $verifiedHash, #[\SensitiveParameter] string $password): void
    {
        $newHash = Hash::make($password);

        DB::transaction(function () use ($user, $verifiedHash, $newHash): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->getKey());
            if ($current->getAuthPassword() !== $verifiedHash) {
                throw ValidationException::withMessages([
                    'current_password' => 'パスワードが変更されています。現在のパスワードを確認して、もう一度入力してください。',
                ]);
            }

            $current->update(['password' => $newHash]);
        });
    }
}
