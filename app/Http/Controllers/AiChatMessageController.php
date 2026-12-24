<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AiChat\SendMessageRequest;
use App\Http\Resources\AiChatSendResource;
use App\Models\AiChatConversation;
use App\UseCases\AiChat\SendMessageAction;
use Illuminate\Http\JsonResponse;

final class AiChatMessageController extends Controller
{
    public function store(SendMessageRequest $request, AiChatConversation $conversation, SendMessageAction $send): JsonResponse
    {
        $result = $send($request->user(), $conversation, $request->validated('content'));

        return AiChatSendResource::make($result)->response();
    }
}
