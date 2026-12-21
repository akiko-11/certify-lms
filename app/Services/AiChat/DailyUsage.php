<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Models\AiChatDailyUsage;
use Illuminate\Support\Str;

final class DailyUsage
{
    /** Called inside the same transaction as message acceptance. */
    public function consume(string $userId, string $date): void
    {
        AiChatDailyUsage::query()->upsert([
            'id' => (string) Str::ulid(),
            'user_id' => $userId,
            'usage_date' => $date,
            'send_count' => 0,
        ], ['user_id', 'usage_date'], ['user_id']);

        $usage = AiChatDailyUsage::query()
            ->where('user_id', $userId)->where('usage_date', $date)
            ->lockForUpdate()->firstOrFail();

        abort_if($usage->send_count >= config('ai-chat.daily_limit'), 429, '本日の利用上限に達しました。');
        $usage->increment('send_count');
    }
}
