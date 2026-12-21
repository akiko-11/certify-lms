<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CertificationStatus;
use App\Enums\ContentStatus;
use App\Models\Section;
use App\Models\User;

final class AiChatSectionAccess
{
    public function isPublished(Section $section): bool
    {
        $section->loadMissing('chapter.part.certification');
        $chapter = $section->chapter;
        $part = $chapter?->part;

        return $section->status === ContentStatus::Published
            && $chapter?->status === ContentStatus::Published
            && $part?->status === ContentStatus::Published
            && $part?->certification?->status === CertificationStatus::Published;
    }

    public function allows(User $user, Section $section): bool
    {
        return $this->isPublished($section) && $user->can('learning.section.view', $section);
    }
}
