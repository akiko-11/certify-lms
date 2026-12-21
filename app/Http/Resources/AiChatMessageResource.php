<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\AiChatMessageStatus;
use App\Models\AiChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AiChatMessage */
final class AiChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role->value,
            'status' => $this->status->value,
            'content' => $this->status === AiChatMessageStatus::Error
                ? 'AI が応答できませんでした。しばらく時間をおいて再度お試しください。'
                : $this->content,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
