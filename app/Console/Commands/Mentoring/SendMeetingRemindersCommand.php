<?php

declare(strict_types=1);

namespace App\Console\Commands\Mentoring;

use App\Enums\NotificationType;
use App\UseCases\Meeting\SendMeetingRemindersAction;
use Illuminate\Console\Command;

final class SendMeetingRemindersCommand extends Command
{
    protected $signature = 'notifications:send-meeting-reminders {--window= : eve または one_hour_before}';

    protected $description = '予約済み面談の前日または1時間前のリマインダーを配信する';

    public function handle(SendMeetingRemindersAction $action): int
    {
        $type = match ($this->option('window')) {
            'eve' => NotificationType::MeetingReminderEve,
            'one_hour_before' => NotificationType::MeetingReminderOneHourBefore,
            default => null,
        };

        if ($type === null) {
            $this->error('--window には eve または one_hour_before を指定してください。');

            return self::INVALID;
        }

        $failures = 0;
        $count = $action($type, $failures);
        $this->info("検索対象の面談 {$count} 件を確認しました。");

        if ($failures > 0) {
            $this->error("配信依頼を保存できなかった面談 {$failures} 件があります。");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
