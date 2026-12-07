<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;

class EnrollmentNotePolicy
{
    public function __construct(private readonly EnrollmentPolicy $enrollmentPolicy) {}

    public function viewAny(User $user, Enrollment $enrollment): bool
    {
        return $this->create($user, $enrollment);
    }

    /** 書き込みActionは、現在の担当割当行をロックした結果を渡す。 */
    public function create(User $user, Enrollment $enrollment, ?bool $lockedAssignment = null): bool
    {
        if ($enrollment->trashed()) {
            return false;
        }

        return match ($user->role) {
            UserRole::Admin => true,
            UserRole::Coach => $lockedAssignment ?? $this->enrollmentPolicy->view($user, $enrollment),
            UserRole::Student => false,
        };
    }

    public function update(User $user, EnrollmentNote $note, ?bool $lockedAssignment = null): bool
    {
        if ($user->role !== UserRole::Admin && $note->author_id !== $user->id) {
            return false;
        }

        $enrollment = $note->enrollment;

        return $enrollment !== null && $this->create($user, $enrollment, $lockedAssignment);
    }

    public function delete(User $user, EnrollmentNote $note, ?bool $lockedAssignment = null): bool
    {
        return $this->update($user, $note, $lockedAssignment);
    }
}
