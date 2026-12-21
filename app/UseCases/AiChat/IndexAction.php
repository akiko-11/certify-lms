<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

final class IndexAction
{
    /** @return Collection<int, AiChatConversation> */
    public function __invoke(User $user): Collection
    {
        abort_unless($user->can('create', AiChatConversation::class), 403);

        return $user->aiChatConversations()
            ->with(['enrollment.certification', 'section'])
            ->latestActivity()
            ->limit(30)
            ->get();
    }
}
