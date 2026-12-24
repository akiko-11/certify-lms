<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Http\Middleware\EnsureAiChatAvailable;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Section;
use App\Models\User;
use App\Services\AiChat\DailyUsage;
use App\Services\AiChat\ExpireResponse;
use App\Services\AiChat\GeminiClient;
use App\Services\AiChat\GeminiResult;
use App\Services\AiChat\PromptBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class SendMessageAction
{
    public function __construct(
        private readonly StoreAction $store,
        private readonly DailyUsage $dailyUsage,
        private readonly ExpireResponse $expire,
        private readonly PromptBuilder $prompts,
        private readonly GeminiClient $gemini,
    ) {}

    /** @return array{conversation: AiChatConversation, user_message: AiChatMessage, assistant_message: AiChatMessage, created: bool} */
    public function __invoke(User $user, AiChatConversation $conversation, string $question): array
    {
        abort_unless($user->can('sendMessage', $conversation), 403);

        return $this->send($user, $conversation, $question);
    }

    /** @return array{conversation: AiChatConversation, user_message?: AiChatMessage, assistant_message?: AiChatMessage, created?: bool} */
    public function startConversation(User $user, ?string $question = null, ?Section $section = null): array
    {
        abort_unless($user->can('create', AiChatConversation::class), 403);
        EnsureAiChatAvailable::ensureAvailable();

        if ($question === null || $question === '') {
            return ['conversation' => ($this->store)($user, $section)];
        }

        return $this->send($user, null, $question, $section);
    }

    private function send(User $user, ?AiChatConversation $conversation, string $question, ?Section $section = null): array
    {
        EnsureAiChatAvailable::ensureAvailable();
        $template = $this->prompts->template();
        $question = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $question) ?? '';
        Validator::make(['content' => $question], ['content' => ['required', 'string', 'max:2000']])->validate();

        // This synchronous Action owns the outermost transaction.
        abort_if(DB::transactionLevel() !== 0, 500, 'AI相談を現在利用できません。');

        try {
            if ($conversation?->isProcessing()) {
                DB::transaction(function () use ($conversation, $user): void {
                    $locked = AiChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);
                    abort_unless($user->can('sendMessage', $locked), 403);
                    ($this->expire)($locked);
                }, 3);
            }

            $accepted = DB::transaction(function () use ($user, $conversation, $question, $template, $section): array {
                $current = $conversation === null
                    ? ($this->store)($user, $section, $question)
                    : AiChatConversation::query()->lockForUpdate()->findOrFail($conversation->getKey());

                abort_unless($user->can('sendMessage', $current), 403);
                ($this->expire)($current);
                abort_if($current->isProcessing(), 409, 'AIが応答中です。');

                $time = now();
                $this->dailyUsage->consume($user->id, $time->copy()->setTimezone('Asia/Tokyo')->toDateString());
                $payload = $this->prompts->build($user, $current, $question, $template);
                $firstAnswer = ! $current->messages()
                    ->where('role', AiChatMessageRole::Assistant)
                    ->where('status', AiChatMessageStatus::Completed)
                    ->exists();
                $position = (int) $current->messages()->max('position');

                $message = $current->messages()->create([
                    'position' => $position + 1,
                    'role' => AiChatMessageRole::User,
                    'status' => AiChatMessageStatus::Completed,
                    'content' => $question,
                ]);
                $response = $current->messages()->create([
                    'position' => $position + 2,
                    'role' => AiChatMessageRole::Assistant,
                    'status' => AiChatMessageStatus::Pending,
                    'content' => '',
                ]);
                $current->update([
                    'pending_response_id' => $response->id,
                    'processing_expires_at' => now()->addSeconds($this->gemini->timeout() + 15),
                    'last_message_at' => $time,
                ]);

                return [$current, $message, $response, $payload, $firstAnswer];
            }, 3);
        } catch (QueryException) {
            $this->databaseFailure();
        }

        [$current, $message, $response, $payload, $firstAnswer] = $accepted;
        $result = $this->generate($payload);
        $this->logResult('answer', $result);

        try {
            $saved = DB::transaction(function () use ($current, $response, $result): ?AiChatConversation {
                $locked = AiChatConversation::query()->lockForUpdate()->find($current->id);
                if ($locked === null || $locked->pending_response_id !== $response->id) {
                    return null;
                }

                ($this->expire)($locked);
                if ($locked->pending_response_id !== $response->id) {
                    return null;
                }

                $response->update($result->metadata() + [
                    'status' => $result->content === null ? AiChatMessageStatus::Error : AiChatMessageStatus::Completed,
                    'content' => $result->content ?? '',
                ]);
                $locked->update(['pending_response_id' => null, 'processing_expires_at' => null]);

                return $locked;
            }, 3);
        } catch (QueryException) {
            $this->databaseFailure();
        }

        abort_if($saved === null, 409, 'AI応答の受付期限が終了しました。');

        if ($firstAnswer && $result->content !== null && config('ai-chat.auto_title')) {
            $this->updateTitle($current, $question, $result->content);
        }

        return [
            'conversation' => $saved->fresh() ?? $saved,
            'user_message' => $message,
            'assistant_message' => $response,
            'created' => $current->wasRecentlyCreated,
        ];
    }

    private function updateTitle(AiChatConversation $conversation, string $question, string $answer): void
    {
        try {
            $current = AiChatConversation::find($conversation->id);
            if ($current === null || $current->title_manually_edited) {
                return;
            }

            $result = $this->generate([
                'systemInstruction' => ['parts' => [['text' => '質問と回答を要約した会話タイトルを100文字以内の1行で返してください。']]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $question."\n\n".$answer]]]],
            ]);
            $title = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $result->content ?? '') ?? '';
            if ($title === '' || mb_strlen($title) > 100 || preg_match('/\R/u', $title) === 1) {
                $this->logResult('title', $result, $result->errorCode ?? 'invalid_title');

                return;
            }

            AiChatConversation::query()->whereKey($conversation->id)
                ->where('title_manually_edited', false)->update(['title' => $title]);
            $this->logResult('title', $result);
        } catch (Throwable) {
            $this->logResult('title', new GeminiResult(errorCode: 'title_update_failed'));
        }
    }

    private function generate(array $payload): GeminiResult
    {
        try {
            $result = $this->gemini->generate($payload);

            return $result->content === null && $result->errorCode === null
                ? new GeminiResult(errorCode: 'invalid_response')
                : $result;
        } catch (Throwable) {
            return new GeminiResult(errorCode: 'communication');
        }
    }

    private function databaseFailure(): never
    {
        $this->logResult('answer', new GeminiResult(errorCode: 'database_write_failed'));
        abort(500, 'AI相談を現在利用できません。');
    }

    private function logResult(string $operation, GeminiResult $result, ?string $errorCode = null): void
    {
        try {
            Log::channel('ai-chat')->info('AI chat operation', [
                'operation' => $operation,
                'error_code' => $errorCode ?? $result->errorCode,
            ] + $result->metadata());
        } catch (Throwable) {
            // A logging failure must not interrupt message processing.
        }
    }
}
