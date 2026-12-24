<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\User;

final class ShowAction
{
    public function __invoke(User $user, AiChatConversation $conversation): AiChatConversation
    {
        abort_unless($user->can('view', $conversation), 403);

        return $conversation->load(['enrollment.certification', 'section', 'messages']);
    }
}
