<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\AiChatContextType;
use App\Enums\EnrollmentStatus;
use App\Models\AiChatConversation;
use App\Models\Section;
use App\Models\User;
use App\Services\AiChatSectionAccess;

final class StoreAction
{
    public function __construct(private readonly AiChatSectionAccess $sectionAccess) {}

    public function __invoke(User $user, ?Section $section = null, ?string $firstQuestion = null): AiChatConversation
    {
        abort_unless($user->can('create', AiChatConversation::class), 403);

        $question = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $firstQuestion ?? '') ?? '';
        $title = $question === '' ? '新規相談' : mb_substr($question, 0, 30);
        $statuses = [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value];
        $enrollments = $user->enrollments()->whereIn('status', $statuses);

        if ($section === null) {
            $enrollment = $user->default_enrollment_id === null
                ? null
                : $enrollments->find($user->default_enrollment_id);

            return $user->aiChatConversations()->create([
                'enrollment_id' => $enrollment?->id,
                'context_type' => $enrollment === null ? AiChatContextType::General : AiChatContextType::Certification,
                'title' => $title,
            ]);
        }

        abort_unless($this->sectionAccess->isPublished($section), 404);
        abort_unless($user->can('learning.section.view', $section), 403);

        $enrollment = $enrollments->where('certification_id', $section->chapter->part->certification_id)->first();
        abort_if($enrollment === null, 403);

        return $user->aiChatConversations()->lockForUpdate()->firstOrCreate(
            ['section_id' => $section->id],
            [
                'enrollment_id' => $enrollment->id,
                'context_type' => AiChatContextType::Section,
                'title' => $title,
            ],
        );
    }
}
