<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/** @mixin DatabaseNotification */
final class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = is_array($this->data) ? $this->data : [];

        return [
            'id' => $this->id,
            'title' => $data['title'] ?? '通知',
            'preview' => $data['message'] ?? $data['body_preview'] ?? '',
            'is_read' => $this->read_at !== null,
            'relative_time' => $this->created_at?->diffForHumans() ?? '',
        ];
    }
}
