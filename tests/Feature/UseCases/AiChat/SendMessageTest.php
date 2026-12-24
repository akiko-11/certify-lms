<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatDailyUsage;
use App\Models\AiChatMessage;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Services\AiChat\GeminiClient;
use App\Services\AiChat\GeminiResult;
use App\UseCases\AiChat\DestroyAction;
use App\UseCases\AiChat\SendMessageAction;
use App\UseCases\AiChat\StoreAction;
use App\UseCases\AiChat\UpdateAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SendMessageTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'ai-chat.enabled' => true,
            'ai-chat.gemini.api_key' => 'test-only',
            'ai-chat.system_prompt' => 'Test template {user_name}',
            'ai-chat.auto_title' => false,
            'ai-chat.daily_limit' => 2,
        ]);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_success_and_failure_preserve_questions_and_share_usage_across_conversations(): void
    {
        $first = AiChatConversation::factory()->create();
        $second = AiChatConversation::factory()->for($first->user)->create();
        $this->mock(GeminiClient::class, function ($mock): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->once()->andReturnUsing(function (): GeminiResult {
                $this->assertSame(0, DB::transactionLevel());

                return new GeminiResult(content: '回答', inputTokens: 12);
            });
            $mock->shouldReceive('generate')->once()->andReturn(new GeminiResult(errorCode: 'timeout'));
        });

        $send = app(SendMessageAction::class);
        $success = $send($first->user, $first, '質問');
        $failure = $send($first->user, $second, '別の質問');

        $this->assertSame(AiChatMessageStatus::Completed, $success['assistant_message']->status);
        $this->assertSame(12, $success['assistant_message']->input_tokens);
        $this->assertSame(AiChatMessageStatus::Error, $failure['assistant_message']->status);
        $this->assertSame('timeout', $failure['assistant_message']->error_code);
        $this->assertSame('別の質問', $failure['user_message']->fresh()->content);
        $this->assertNull($second->fresh()->pending_response_id);
        $this->assertSame(2, AiChatDailyUsage::query()->sole()->send_count);
        $this->assertRejected(429, fn () => $send($first->user, $first, '上限超過'));
        $this->assertDatabaseCount('ai_chat_messages', 4);
    }

    public function test_jst_midnight_starts_a_new_usage_day(): void
    {
        config(['ai-chat.daily_limit' => 1]);
        $conversation = AiChatConversation::factory()->create();
        $this->answerWith(new GeminiResult(content: '回答'), 2);

        $this->travelTo(Carbon::parse('2026-12-21 14:59:59 UTC'));
        app(SendMessageAction::class)($conversation->user, $conversation, '前日');
        $this->travel(1)->second();
        app(SendMessageAction::class)($conversation->user, $conversation, '翌日');

        $this->assertDatabaseHas('ai_chat_daily_usages', ['usage_date' => '2026-12-21', 'send_count' => 1]);
        $this->assertDatabaseHas('ai_chat_daily_usages', ['usage_date' => '2026-12-22', 'send_count' => 1]);
    }

    #[TestWith([null])]
    #[TestWith(['カスタム相談です。{user_name}さんへ回答してください。'])]
    #[Group('external-api')]
    #[Group('gemini')]
    public function test_prompt_uses_environment_override_or_default_and_inserts_student_name(?string $override): void
    {
        $conversation = AiChatConversation::factory()->create();
        config(['ai-chat.system_prompt' => $this->loadPromptConfiguration($override)]);
        $name = $conversation->user->name;
        $expected = $override === null
            ? <<<PROMPT
                あなたはCertify LMSの資格学習を支援するAIアシスタントです。
                受講生の名前は{$name}です。

                受講生の質問に対して、正確かつ分かりやすく回答してください。
                学習コンテキストが提供されている場合は、その内容を考慮してください。
                必要に応じて具体例を用い、受講生の理解を促してください。
                不確実な情報については断定せず、その旨を伝えてください。
                PROMPT
            : "カスタム相談です。{$name}さんへ回答してください。";

        $this->mock(GeminiClient::class, function ($mock) use ($expected): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->once()->andReturnUsing(function (array $payload) use ($expected): GeminiResult {
                $this->assertSame($expected, $payload['systemInstruction']['parts'][0]['text']);

                return new GeminiResult(content: '回答');
            });
        });

        app(SendMessageAction::class)($conversation->user, $conversation, '質問');
    }

    #[TestWith([''])]
    #[TestWith(['氏名プレースホルダーなし'])]
    #[Group('external-api')]
    #[Group('gemini')]
    public function test_invalid_prompt_is_rejected_before_acceptance(string $override): void
    {
        $conversation = AiChatConversation::factory()->create();
        config(['ai-chat.system_prompt' => $this->loadPromptConfiguration($override)]);
        $this->answerWith(new GeminiResult, 0);

        $this->assertRejected(500, fn () => app(SendMessageAction::class)($conversation->user, $conversation, '質問'));
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
        $this->assertDatabaseCount('ai_chat_messages', 0);
    }

    public function test_blank_question_is_rejected_before_acceptance(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->answerWith(new GeminiResult, 0);
        $send = app(SendMessageAction::class);

        try {
            $send($conversation->user, $conversation, "　 \n\t");
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('content', $exception->errors());
        }

        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
        $this->assertDatabaseCount('ai_chat_messages', 0);
    }

    public function test_initial_question_is_atomic_with_conversation_creation(): void
    {
        $owner = AiChatConversation::factory()->create()->user;
        config(['ai-chat.daily_limit' => 0]);
        $this->answerWith(new GeminiResult(content: '回答'));
        $send = app(SendMessageAction::class);
        $this->assertRejected(429, fn () => $send->startConversation($owner, '上限超過'));
        $this->assertDatabaseCount('ai_chat_conversations', 1);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);

        config(['ai-chat.daily_limit' => 1]);
        $empty = $send->startConversation($owner)['conversation'];
        $this->assertSame('新規相談', $empty->title);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
        $saved = $send->startConversation($owner, str_repeat('学', 31));
        $this->assertSame(str_repeat('学', 30), $saved['conversation']->title);
        $this->assertSame(1, AiChatDailyUsage::query()->sole()->send_count);
    }

    public function test_active_response_blocks_send_and_delete_and_expired_response_can_be_deleted(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $pending = AiChatMessage::factory()->for($conversation, 'conversation')->create([
            'role' => AiChatMessageRole::Assistant,
            'status' => AiChatMessageStatus::Pending,
        ]);
        $conversation->update(['pending_response_id' => $pending->id, 'processing_expires_at' => now()->addMinute()]);
        $this->answerWith(new GeminiResult, 0);

        $this->assertRejected(409, fn () => app(SendMessageAction::class)($conversation->user, $conversation, '質問'));
        $this->assertRejected(409, fn () => app(DestroyAction::class)($conversation->user, $conversation));
        $this->travel(2)->minutes();
        app(DestroyAction::class)($conversation->user, $conversation);
        $this->assertModelMissing($conversation);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
    }

    public function test_a_new_send_recovers_an_expired_response_before_acceptance(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $pending = AiChatMessage::factory()->for($conversation, 'conversation')->create([
            'role' => AiChatMessageRole::Assistant,
            'status' => AiChatMessageStatus::Pending,
        ]);
        $conversation->update(['pending_response_id' => $pending->id, 'processing_expires_at' => now()->subSecond()]);
        $this->answerWith(new GeminiResult(content: '回答'));

        app(SendMessageAction::class)($conversation->user, $conversation, '新しい質問');

        $this->assertSame(AiChatMessageStatus::Error, $pending->fresh()->status);
        $this->assertSame('processing_expired', $pending->fresh()->error_code);
        $this->assertNull($conversation->fresh()->pending_response_id);
        $this->assertSame(1, AiChatDailyUsage::query()->sole()->send_count);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_send_refuses_to_call_gemini_inside_an_outer_transaction(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->answerWith(new GeminiResult, 0);

        DB::transaction(function () use ($conversation): void {
            $this->assertRejected(500, fn () => app(SendMessageAction::class)($conversation->user, $conversation, '質問'));
        });

        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
        $this->assertDatabaseCount('ai_chat_messages', 0);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_scheduler_recovery_prevents_a_late_result_from_overwriting_new_response(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->mock(GeminiClient::class, function ($mock) use ($conversation): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->once()->andReturnUsing(function () use ($conversation): GeminiResult {
                $this->travel(2)->minutes();
                $this->artisan('ai-chat:expire-responses')->assertExitCode(0);

                app(SendMessageAction::class)($conversation->user, $conversation->fresh(), '再質問');

                return new GeminiResult(content: '古い回答');
            });
            $mock->shouldReceive('generate')->once()->andReturn(new GeminiResult(content: '新しい回答'));
        });

        $this->assertRejected(409, fn () => app(SendMessageAction::class)($conversation->user, $conversation, '最初の質問'));
        $messages = $conversation->messages()->get();
        $this->assertSame('processing_expired', $messages[1]->error_code);
        $this->assertSame('新しい回答', $messages[3]->content);
        $this->assertSame(2, AiChatDailyUsage::query()->sole()->send_count);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_prompt_contains_only_allowed_context_and_latest_successful_pairs(): void
    {
        $owner = AiChatConversation::factory()->create()->user;
        $certification = Certification::factory()->published()->create(['name' => '資格名']);
        $enrollment = Enrollment::factory()->for($owner)->for($certification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create(['title' => 'Part見出し']);
        $chapter = Chapter::factory()->forPart($part)->published()->create(['title' => 'Chapter見出し']);
        $section = Section::factory()->forChapter($chapter)->published()->create(['title' => 'Section見出し', 'body' => '教材本文の印']);
        $conversation = app(StoreAction::class)($owner, $section);

        foreach (range(1, 12) as $pair) {
            AiChatMessage::factory()->for($conversation, 'conversation')->create(['position' => $pair * 2 - 1, 'content' => "質問{$pair}"]);
            AiChatMessage::factory()->for($conversation, 'conversation')->create([
                'position' => $pair * 2,
                'content' => "回答{$pair}",
                'role' => AiChatMessageRole::Assistant,
                'status' => $pair === 11 ? AiChatMessageStatus::Error : AiChatMessageStatus::Completed,
            ]);
        }

        $this->mock(GeminiClient::class, function ($mock) use ($owner, $section, $conversation): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->once()->andReturnUsing(function (array $payload) use ($owner, $section, $conversation): GeminiResult {
                $instruction = $payload['systemInstruction']['parts'][0]['text'];
                foreach ([$owner->name, '資格名', 'Part見出し', 'Chapter見出し', 'Section見出し'] as $present) {
                    $this->assertStringContainsString($present, $instruction);
                }
                foreach ([$owner->email, $owner->id, $section->id, $conversation->id, '教材本文の印'] as $absent) {
                    $this->assertStringNotContainsString($absent, $instruction);
                }

                $expected = [];
                foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10, 12] as $pair) {
                    $expected[] = "質問{$pair}";
                    $expected[] = "回答{$pair}";
                }
                $expected[] = '今回の質問';
                $this->assertSame($expected, array_map(fn (array $turn): string => $turn['parts'][0]['text'], $payload['contents']));
                $this->assertSame(['user', 'model', 'user'], array_slice(array_column($payload['contents'], 'role'), -3));

                return new GeminiResult(content: '今回の回答');
            });
        });

        app(SendMessageAction::class)($owner, $conversation, '今回の質問');
        $enrollment->update(['status' => 'failed']);
        $this->assertRejected(403, fn () => app(SendMessageAction::class)($owner, $conversation, '権限喪失後'));
        $this->assertSame(1, AiChatDailyUsage::query()->sole()->send_count);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_first_success_after_failure_generates_title_once(): void
    {
        config(['ai-chat.auto_title' => true, 'ai-chat.daily_limit' => 3]);
        $conversation = AiChatConversation::factory()->create();
        $this->mock(GeminiClient::class, function ($mock): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->times(4)->andReturn(
                new GeminiResult(errorCode: 'timeout'),
                new GeminiResult(content: '回答'),
                new GeminiResult(content: '自動タイトル'),
                new GeminiResult(content: '次の回答'),
            );
        });

        $send = app(SendMessageAction::class);
        $send($conversation->user, $conversation, '失敗');
        $send($conversation->user, $conversation, '最初の成功');
        $send($conversation->user, $conversation, '次の成功');
        $this->assertSame('自動タイトル', $conversation->fresh()->title);
        $this->assertSame(3, AiChatDailyUsage::query()->sole()->send_count);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_manual_edit_during_title_generation_is_preserved(): void
    {
        config(['ai-chat.auto_title' => true]);
        $conversation = AiChatConversation::factory()->create();
        $this->mock(GeminiClient::class, function ($mock) use ($conversation): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->once()->andReturn(new GeminiResult(content: '回答'));
            $mock->shouldReceive('generate')->once()->andReturnUsing(function () use ($conversation): GeminiResult {
                app(UpdateAction::class)($conversation->user, $conversation, '手動タイトル');

                return new GeminiResult(content: '自動タイトル');
            });
        });

        $result = app(SendMessageAction::class)($conversation->user, $conversation, '質問');
        $this->assertSame('手動タイトル', $result['conversation']->title);
        $this->assertSame(AiChatMessageStatus::Completed, $result['assistant_message']->status);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_title_failure_keeps_successful_answer_and_existing_title(): void
    {
        config(['ai-chat.auto_title' => true]);
        $conversation = AiChatConversation::factory()->create();
        $this->mock(GeminiClient::class, function ($mock): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->twice()->andReturn(
                new GeminiResult(content: '回答'),
                new GeminiResult(errorCode: 'timeout'),
            );
        });

        $result = app(SendMessageAction::class)($conversation->user, $conversation, '質問');
        $this->assertSame($conversation->title, $result['conversation']->title);
        $this->assertSame(AiChatMessageStatus::Completed, $result['assistant_message']->status);
        $this->assertSame(1, AiChatDailyUsage::query()->sole()->send_count);
    }

    private function loadPromptConfiguration(?string $override): mixed
    {
        $key = 'AI_CHAT_SYSTEM_PROMPT';
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;
        $previousProcess = getenv($key);

        try {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
            if ($override !== null) {
                $_ENV[$key] = $override;
            }

            $configuration = require config_path('ai-chat.php');

            return $configuration['system_prompt'];
        } finally {
            unset($_ENV[$key], $_SERVER[$key]);
            if ($previousEnv !== null) {
                $_ENV[$key] = $previousEnv;
            }
            if ($previousServer !== null) {
                $_SERVER[$key] = $previousServer;
            }
            putenv($previousProcess === false ? $key : $key.'='.$previousProcess);
        }
    }

    private function answerWith(GeminiResult $result, int $times = 1): void
    {
        $this->mock(GeminiClient::class, function ($mock) use ($result, $times): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->times($times)->andReturn($result);
        });
    }

    private function assertRejected(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
