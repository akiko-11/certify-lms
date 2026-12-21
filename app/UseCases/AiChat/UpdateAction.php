<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class UpdateAction
{
    public function __invoke(User $user, AiChatConversation $conversation, string $title): AiChatConversation
    {
        abort_unless($user->can('update', $conversation), 403);

        $title = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $title) ?? '';
        Validator::make(['title' => $title], ['title' => ['required', 'string', 'max:100']])->validate();

        return DB::transaction(function () use ($conversation, $title): AiChatConversation {
            $current = AiChatConversation::query()->lockForUpdate()->findOrFail($conversation->getKey());
            $current->update(['title' => $title, 'title_manually_edited' => true]);

            return $current;
        });
    }
}
