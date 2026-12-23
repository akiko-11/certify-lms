<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\User;

class CertificatePolicy
{
    public function download(User $user, Certificate $certificate): bool
    {
        return match ($user->role) {
            UserRole::Admin => true,
            UserRole::Student => $certificate->user_id === $user->id
                && ! $user->trashed()
                && in_array($user->status, [UserStatus::InProgress, UserStatus::Graduated], true),
            UserRole::Coach => $certificate->loadMissing('certification.coaches')
                ->certification?->coaches->contains('id', $user->id) ?? false,
            default => false,
        };
    }
}
