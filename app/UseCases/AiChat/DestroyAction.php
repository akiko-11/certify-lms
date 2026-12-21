<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\User;
use App\Services\AiChat\ExpireResponse;
use Illuminate\Support\Facades\DB;

final class DestroyAction
{
    public function __construct(private readonly ExpireResponse $expire) {}

    public function __invoke(User $user, AiChatConversation $conversation): void
    {
        abort_unless($user->can('delete', $conversation), 403);

        DB::transaction(function () use ($conversation): void {
            $current = AiChatConversation::query()->lockForUpdate()->findOrFail($conversation->getKey());
            ($this->expire)($current);
            abort_if($current->isProcessing(), 409, '応答処理中の会話は削除できません。');

            $current->delete();
        });
    }
}
