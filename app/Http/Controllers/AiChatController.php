<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiChatContextType;
use App\Http\Requests\AiChat\StoreConversationRequest;
use App\Http\Requests\AiChat\UpdateConversationRequest;
use App\Http\Resources\AiChatMessageResource;
use App\Http\Resources\AiChatSendResource;
use App\Models\AiChatConversation;
use App\Models\Section;
use App\UseCases\AiChat\DestroyAction;
use App\UseCases\AiChat\IndexAction;
use App\UseCases\AiChat\SendMessageAction;
use App\UseCases\AiChat\ShowAction;
use App\UseCases\AiChat\UpdateAction;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AiChatController extends Controller
{
    public function index(Request $request, IndexAction $index): View|RedirectResponse
    {
        $latest = $index($request->user())->first();

        return $latest === null
            ? view('ai-chat.empty-state')
            : redirect()->route('ai-chat.conversations.show', $latest);
    }

    public function store(StoreConversationRequest $request, SendMessageAction $send): JsonResponse|RedirectResponse
    {
        if ($request->validated('source') === 'widget') {
            $sectionId = $request->validated('section_id');
            $section = $sectionId === null ? null : Section::findOrFail($sectionId);
            $result = $send->startConversation($request->user(), $request->validated('message'), $section);

            return AiChatSendResource::make($result)->response();
        }

        try {
            $result = $send->startConversation($request->user(), $request->validated('message'));
        } catch (HttpException $exception) {
            if (! $request->expectsJson() && $exception->getStatusCode() === 429) {
                return back()->withInput()->with('ai_chat_creation_limit', true)->with('error', '本日の利用上限に達しました。明日 0:00 以降に再度ご利用ください。');
            }

            throw $exception;
        }

        return redirect()->route('ai-chat.conversations.show', $result['conversation']);
    }

    public function show(Request $request, AiChatConversation $conversation, ShowAction $show, IndexAction $index): View|JsonResponse
    {
        $conversation = $show($request->user(), $conversation);
        if ($request->expectsJson()) {
            if ($request->boolean('widget')) {
                $sectionId = $request->query('section_id');
                $isSection = $conversation->context_type === AiChatContextType::Section;
                abort_unless(
                    $sectionId === null ? ! $isSection : $isSection && $conversation->section_id === $sectionId,
                    404,
                );
            }

            return response()->json([
                'messages' => AiChatMessageResource::collection($conversation->messages)->resolve($request),
                'context_label' => $conversation->section !== null
                    ? '📚 '.$conversation->section->title
                    : ($conversation->enrollment?->certification !== null
                        ? '🎓 '.$conversation->enrollment->certification->name
                        : ($conversation->context_type === AiChatContextType::Section ? '教材相談' : '全般相談')),
                'can_send' => $request->user()->can('sendMessage', $conversation),
            ]);
        }

        return view('ai-chat.show', [
            'conversation' => $conversation,
            'historyAll' => $index($request->user()),
            'canSend' => $request->user()->can('sendMessage', $conversation),
        ]);
    }

    public function update(UpdateConversationRequest $request, AiChatConversation $conversation, UpdateAction $update): RedirectResponse
    {
        $update($request->user(), $conversation, $request->validated('title'));

        return redirect()->route('ai-chat.conversations.show', $conversation);
    }

    public function destroy(Request $request, AiChatConversation $conversation, DestroyAction $destroy): RedirectResponse
    {
        $destroy($request->user(), $conversation);

        return redirect()->route('ai-chat.index');
    }
}
