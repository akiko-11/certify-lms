<?php

declare(strict_types=1);

namespace App\UseCases\SettingsProfile;

use App\Models\User;
use Illuminate\Support\Arr;

final class UpdateProfileAction
{
    /** @param array{name: string, bio?: ?string, meeting_url?: string} $validated */
    public function __invoke(User $user, array $validated): void
    {
        $user->update(Arr::only($validated, ['name', 'bio', 'meeting_url']));
    }
}
