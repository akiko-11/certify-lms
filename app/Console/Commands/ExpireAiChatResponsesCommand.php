<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AiChatConversation;
use App\Services\AiChat\ExpireResponse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ExpireAiChatResponsesCommand extends Command
{
    protected $signature = 'ai-chat:expire-responses';

    protected $description = 'Mark expired AI chat responses as failed';

    public function handle(ExpireResponse $expire): int
    {
        AiChatConversation::query()
            ->whereNotNull('pending_response_id')
            ->where('processing_expires_at', '<=', now())
            ->select(['id', 'pending_response_id'])
            ->chunkById(100, function ($conversations) use ($expire): void {
                foreach ($conversations as $candidate) {
                    DB::transaction(function () use ($candidate, $expire): void {
                        $current = AiChatConversation::query()->lockForUpdate()->find($candidate->id);
                        if ($current !== null && $current->pending_response_id === $candidate->pending_response_id) {
                            $expire($current);
                        }
                    });
                }
            });

        return self::SUCCESS;
    }
}
