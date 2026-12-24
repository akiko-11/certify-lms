<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Enums\AiChatContextType;
use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\User;

final class PromptBuilder
{
    public function template(): string
    {
        $template = config('ai-chat.system_prompt');
        abort_unless(is_string($template) && str_contains($template, '{user_name}'), 500, 'AI相談を現在利用できません。');

        return $template;
    }

    public function build(User $user, AiChatConversation $conversation, string $question, string $template): array
    {
        $context = array_filter([
            '資格' => $conversation->enrollment?->certification?->name,
        ]);
        if ($conversation->context_type === AiChatContextType::Section) {
            $section = $conversation->section;
            $context = array_filter($context + [
                'Part' => $section?->chapter?->part?->title,
                'Chapter' => $section?->chapter?->title,
                'Section' => $section?->title,
            ]);
        }

        $instruction = str_replace('{user_name}', (string) $user->name, $template);
        if ($context !== []) {
            $instruction .= "\n\n".json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        $pairs = AiChatMessage::query()->from('ai_chat_messages as answers')
            ->join('ai_chat_messages as questions', function ($join) {
                $join->on('questions.conversation_id', '=', 'answers.conversation_id')
                    ->whereRaw('questions.position + 1 = answers.position');
            })
            ->where('answers.conversation_id', $conversation->id)
            ->where('answers.role', AiChatMessageRole::Assistant->value)
            ->where('answers.status', AiChatMessageStatus::Completed->value)
            ->where('questions.role', AiChatMessageRole::User->value)
            ->where('questions.status', AiChatMessageStatus::Completed->value)
            ->orderByDesc('answers.position')->limit(10)
            ->toBase()->get(['questions.content as question', 'answers.content as answer']);

        $contents = [];
        foreach ($pairs->reverse() as $pair) {
            $contents[] = ['role' => 'user', 'parts' => [['text' => $pair->question]]];
            $contents[] = ['role' => 'model', 'parts' => [['text' => $pair->answer]]];
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $question]]];

        return ['systemInstruction' => ['parts' => [['text' => $instruction]]], 'contents' => $contents];
    }
}
