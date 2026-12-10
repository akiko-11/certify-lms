<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class AnnouncementRecipients
{
    public function certifications(): Builder
    {
        return Certification::query()->whereIn('status', [CertificationStatus::Published, CertificationStatus::Archived]);
    }

    public function students(): Builder
    {
        return User::query()->where('role', UserRole::Student)->where('status', UserStatus::InProgress);
    }

    public function learningStudentIds(Certification $certification): Collection
    {
        // Enrollment status changes can also update the user, so acquire enrollment locks first.
        return Enrollment::query()->where('certification_id', $certification->id)->learning()
            ->orderBy('user_id')->sharedLock()->pluck('user_id');
    }

    public function lockStudents(Collection $candidateIds): Collection
    {
        return $candidateIds->sort()->chunk(500)->flatMap(fn (Collection $chunk) => $this->students()
            ->whereKey($chunk->all())->orderBy('id')->lockForUpdate()->get(['id', 'name']));
    }
}
