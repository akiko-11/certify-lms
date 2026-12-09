<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Notifications\BusinessNotificationMail;
use InvalidArgumentException;

final class NotificationEvent
{
    public function __construct(
        public readonly NotificationType $type,
        public readonly ChatMessage|Meeting|QaReply $source,
        private readonly string $actorName,
    ) {}

    public function attributes(): array
    {
        $scheduledAt = $this->scheduledAt();
        $data = [
            'notification_type' => $this->type->value,
            'title' => $this->type->title(),
            'message' => $this->type->message($this->actorName),
        ];
        if ($scheduledAt !== null) {
            $data['scheduled_at'] = $scheduledAt;
            $data['message'] .= ' 面談日時：'.$scheduledAt;
        }

        return [
            'type' => $this->type->value,
            'source_id' => $this->source->id,
            'chat_room_id' => $this->source instanceof ChatMessage ? $this->source->chat_room_id : null,
            'qa_thread_id' => $this->source instanceof QaReply ? $this->source->qa_thread_id : null,
            'qa_reply_id' => $this->source instanceof QaReply ? $this->source->id : null,
            'data' => $data,
        ];
    }

    public function mail(): BusinessNotificationMail
    {
        $targetId = match (true) {
            $this->source instanceof ChatMessage => $this->source->chat_room_id,
            $this->source instanceof QaReply => $this->source->qa_thread_id,
            default => $this->source->id,
        };

        $baseUrl = config('app.url');
        $parts = is_string($baseUrl) && filter_var($baseUrl, FILTER_VALIDATE_URL) ? parse_url($baseUrl) : false;
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The configured application URL is invalid for notification mail.');
        }

        return new BusinessNotificationMail(
            $this->type->title(),
            $this->type->message($this->actorName),
            rtrim($baseUrl, '/').route($this->type->routeName(), $targetId, absolute: false),
            $this->scheduledAt(),
        );
    }

    private function scheduledAt(): ?string
    {
        return $this->source instanceof Meeting ? $this->source->scheduled_at->format('Y-m-d H:i') : null;
    }
}
