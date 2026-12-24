<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;

final class ExpireResponse
{
    /** Called with the conversation row locked. */
    public function __invoke(AiChatConversation $conversation): void
    {
        if (! $conversation->isProcessing() || $conversation->processing_expires_at?->isFuture()) {
            return;
        }

        $response = $conversation->messages()->find($conversation->pending_response_id);
        if ($response?->status === AiChatMessageStatus::Pending) {
            $response->update(['status' => AiChatMessageStatus::Error, 'error_code' => 'processing_expired']);
        }

        $conversation->update(['pending_response_id' => null, 'processing_expires_at' => null]);
    }
}
