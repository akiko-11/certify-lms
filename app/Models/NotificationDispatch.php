<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NotificationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class NotificationDispatch extends Model
{
    protected $fillable = ['event_key', 'type', 'source_id', 'recipient_id', 'context'];

    protected $casts = [
        'type' => NotificationType::class,
        'context' => 'array',
        'enqueued_at' => 'datetime',
    ];

    use HasUlids;

    public function scopeIncompleteChatExpansion(Builder $query): Builder
    {
        return $query->where('type', NotificationType::ChatMessage->value)
            ->whereRaw("JSON_LENGTH(context, '$.recipient_ids') > 0")
            ->whereRaw("NOT (fanout_cursor <=> JSON_UNQUOTE(JSON_EXTRACT(context, '$.recipient_ids[last]')))");
    }
}
