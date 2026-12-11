<?php

declare(strict_types=1);

namespace App\Enums;

enum NotificationType: string
{
    case ChatMessage = 'chat_message_received';
    case MeetingReserved = 'meeting_reserved';
    case MeetingCanceled = 'meeting_canceled';
    case MeetingReminderEve = 'meeting_reminder_eve';
    case MeetingReminderOneHourBefore = 'meeting_reminder_one_hour_before';
    case QaReply = 'qa_reply_received';
    case AdminAnnouncement = 'admin_announcement';

    public function title(): string
    {
        return match ($this) {
            self::ChatMessage => '新しいメッセージが届きました',
            self::MeetingReserved => '面談が予約されました',
            self::MeetingCanceled => '面談がキャンセルされました',
            self::MeetingReminderEve => '前日リマインド',
            self::MeetingReminderOneHourBefore => '1時間前リマインド',
            self::QaReply => '質問への回答がありました',
            self::AdminAnnouncement => '運営からのお知らせ',
        };
    }

    public function message(string $actorName): string
    {
        return match ($this) {
            self::ChatMessage => "{$actorName}さんからメッセージが届きました。",
            self::MeetingReserved => "{$actorName}さんとの面談が予約されました。",
            self::MeetingCanceled => "{$actorName}さんとの面談がキャンセルされました。",
            self::MeetingReminderEve, self::MeetingReminderOneHourBefore => throw new \LogicException('Reminder summaries require a meeting and certification.'),
            self::QaReply => "投稿した質問に{$actorName}さんから回答がありました。",
            self::AdminAnnouncement => '運営からお知らせが届きました。',
        };
    }

    public function routeName(): string
    {
        return match ($this) {
            self::ChatMessage => 'chat.show',
            self::MeetingReserved, self::MeetingCanceled, self::MeetingReminderEve, self::MeetingReminderOneHourBefore => 'meetings.show',
            self::QaReply => 'qa-board.show',
            self::AdminAnnouncement => 'notifications.show',
        };
    }

    public function targetColumn(): string
    {
        return match ($this) {
            self::ChatMessage => 'chat_room_id',
            self::MeetingReserved, self::MeetingCanceled, self::MeetingReminderEve, self::MeetingReminderOneHourBefore => 'source_id',
            self::QaReply => 'qa_thread_id',
            self::AdminAnnouncement => 'id',
        };
    }

    public function isMeetingReminder(): bool
    {
        return $this === self::MeetingReminderEve || $this === self::MeetingReminderOneHourBefore;
    }
}
