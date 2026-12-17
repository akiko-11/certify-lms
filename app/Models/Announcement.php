<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AnnouncementTargetType;
use App\Enums\NotificationType;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class Announcement extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'title', 'body', 'target_type', 'target_certification_id', 'target_certification_name',
        'target_user_id', 'target_user_name', 'created_by_user_id', 'created_by_name',
        'dispatched_count', 'dispatched_at', 'submission_token',
        'fanout_cursor', 'fanout_completed_at', 'dispatch_failed_at',
    ];

    protected $casts = [
        'target_type' => AnnouncementTargetType::class,
        'dispatched_count' => 'integer',
        'dispatched_at' => 'datetime',
        'fanout_completed_at' => 'datetime',
        'dispatch_failed_at' => 'datetime',
    ];

    public function summary(): string
    {
        $singleLine = trim(preg_replace('/\s+/u', ' ', $this->body) ?? $this->body);

        return mb_strlen($singleLine) > 120 ? mb_substr($singleLine, 0, 119).'…' : $singleLine;
    }

    public function notificationAttributes(): array
    {
        return [
            'type' => NotificationType::AdminAnnouncement->value,
            'source_id' => $this->id,
            'data' => [
                'notification_type' => NotificationType::AdminAnnouncement->value,
                'title' => $this->title,
                'message' => $this->summary(),
                'body' => $this->body,
            ],
        ];
    }
}
