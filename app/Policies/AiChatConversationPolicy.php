<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\AiChatContextType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\User;
use App\Services\AiChatSectionAccess;

final class AiChatConversationPolicy
{
    public function __construct(private readonly AiChatSectionAccess $sectionAccess) {}

    public function create(User $user): bool
    {
        return $user->role === UserRole::Student && $user->status === UserStatus::InProgress;
    }

    public function view(User $user, AiChatConversation $conversation): bool
    {
        return $this->create($user) && $conversation->user_id === $user->id;
    }

    public function update(User $user, AiChatConversation $conversation): bool
    {
        return $this->view($user, $conversation);
    }

    public function delete(User $user, AiChatConversation $conversation): bool
    {
        return $this->view($user, $conversation);
    }

    public function sendMessage(User $user, AiChatConversation $conversation): bool
    {
        if (! $this->view($user, $conversation)) {
            return false;
        }

        if ($conversation->context_type !== AiChatContextType::Section) {
            return true;
        }

        $section = $conversation->section;

        return $section !== null && $this->sectionAccess->allows($user, $section);
    }
}
