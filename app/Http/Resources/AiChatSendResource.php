<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\AiChatMessageStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

final class AiChatSendResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $result = $this->resource;
        $conversation = $result['conversation'];

        return [
            'user_message' => AiChatMessageResource::make($result['user_message'])->resolve($request),
            'assistant_message' => AiChatMessageResource::make($result['assistant_message'])->resolve($request),
            'conversation' => [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'breadcrumb_title' => Str::limit($conversation->title, 24),
            ],
        ];
    }

    public function withResponse(Request $request, JsonResponse $response): void
    {
        $result = $this->resource;
        $status = $result['assistant_message']->status === AiChatMessageStatus::Error
            ? 502
            : ($result['created'] ? 201 : 200);

        $response->setStatusCode($status);
    }
}
