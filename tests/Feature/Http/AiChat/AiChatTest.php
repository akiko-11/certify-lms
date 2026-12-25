<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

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
use App\Models\User;
use App\Services\AiChat\GeminiClient;
use App\Services\AiChat\GeminiResult;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AiChatTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        config([
            'ai-chat.enabled' => true,
            'ai-chat.auto_title' => false,
            'ai-chat.gemini.api_key' => 'test-only-key',
            'ai-chat.gemini.model' => 'hidden-test-model',
            'ai-chat.system_prompt' => 'Test {user_name}',
            'ai-chat.daily_limit' => 1,
        ]);
    }

    public function test_index_shows_empty_state_then_latest_conversation_and_allows_empty_creation(): void
    {
        $this->actingAs(User::factory()->student()->inProgress()->create());
        $this->get(route('ai-chat.index'))->assertOk()->assertViewIs('ai-chat.empty-state');

        $this->post(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => ''])
            ->assertRedirect(route('ai-chat.conversations.show', $conversation = AiChatConversation::query()->sole()));

        $this->get(route('ai-chat.index'))->assertRedirect(route('ai-chat.conversations.show', $conversation));
        $this->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()->assertSee('data-message-list')->assertSee('まだメッセージはありません');

        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
    }

    public function test_invalid_html_conversation_forms_render_without_restoring_arrays(): void
    {
        $this->actingAs(User::factory()->student()->inProgress()->create());
        $index = route('ai-chat.index');

        $this->from($index)->post(route('ai-chat.conversations.store'), [
            'source' => 'full-screen',
            'message' => ['不正な配列'],
        ])->assertRedirect($index)->assertSessionHasErrors('message');
        $this->get($index)->assertOk()->assertSee('id="message-error"', false)
            ->assertDontSee('不正な配列');
        $this->assertDatabaseCount('ai_chat_conversations', 0);

        $this->post(route('ai-chat.conversations.store'), ['source' => 'full-screen'])
            ->assertRedirect();
        $conversation = AiChatConversation::query()->sole();
        $detail = route('ai-chat.conversations.show', $conversation);
        $this->from($detail)->patch(route('ai-chat.conversations.update', $conversation), [
            'title' => ['不正な配列'],
        ])->assertRedirect($detail)->assertSessionHasErrors('title');
        $this->get($detail)->assertOk()->assertSee('id="title-error"', false)
            ->assertSee($conversation->title)->assertDontSee('不正な配列');
        $this->assertSame($conversation->title, $conversation->fresh()->title);
        $this->assertDatabaseCount('ai_chat_messages', 0);
    }

    public function test_feature_availability_and_navigation(): void
    {
        $student = User::factory()->student()->inProgress()->create(['name' => '山田 太郎']);
        $this->actingAs($student);
        $this->get(route('dashboard.index'))
            ->assertOk()->assertSee(route('ai-chat.index'))->assertSee('data-ai-chat-widget')
            ->assertSee('data-viewer-initials="山田"', false);
        config(['ai-chat.enabled' => false]);
        $this->get(route('ai-chat.index'))->assertNotFound();
        $this->get(route('dashboard.index'))
            ->assertOk()->assertDontSee(route('ai-chat.index'))->assertDontSee('data-ai-chat-widget');

        config(['ai-chat.enabled' => true, 'ai-chat.gemini.api_key' => null]);
        $this->get(route('ai-chat.index'))->assertStatus(500)->assertViewIs('ai-chat.unavailable');
        $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => '質問'])
            ->assertStatus(500)->assertExactJson(['message' => 'AI相談を現在利用できません。']);
        $this->assertDatabaseCount('ai_chat_conversations', 0);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
    }

    public function test_user_status_role_and_ownership_are_enforced(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $url = route('ai-chat.conversations.show', $conversation);
        $this->get($url)->assertRedirect(route('login'));

        $admin = User::factory()->admin()->inProgress()->create();
        $this->actingAs($admin)->getJson(route('ai-chat.index'))->assertForbidden();

        foreach ([
            User::factory()->student()->graduated()->create(),
            User::factory()->coach()->inProgress()->create(),
            $admin,
            User::factory()->student()->inProgress()->create(),
        ] as $user) {
            $this->actingAs($user)->getJson($url)->assertForbidden();
        }

        $this->patchJson($url, ['title' => '変更'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '質問'])
            ->assertForbidden();

        $this->actingAs($conversation->user)
            ->getJson(route('ai-chat.conversations.show', (string) Str::ulid()))
            ->assertNotFound();
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_initial_question_and_successful_ajax_reply_use_same_send_path(): void
    {
        $this->actingAs(User::factory()->student()->inProgress()->create(['name' => '山田 太郎']));
        $this->fakeGemini(new GeminiResult(content: '初回回答'));

        $this->post(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => '初回質問'])
            ->assertRedirect(route('ai-chat.conversations.show', $started = AiChatConversation::query()->sole()));
        $this->assertSame('初回質問', $started->title);
        $this->get(route('ai-chat.conversations.show', $started))
            ->assertSeeText('初回回答')
            ->assertSeeText('山田')
            ->assertSee('data-viewer-initials="山田"', false)
            ->assertSee('data-ai-chat-breadcrumb', false)
            ->assertSee('data-history-conversation-title="'.$started->id.'"', false);

        config(['ai-chat.daily_limit' => 2]);
        $empty = AiChatConversation::factory()->for($started->user)->create();
        $this->fakeGemini(new GeminiResult(content: '通常回答', model: 'hidden-success-model', elapsedMs: 1));
        $this->postJson(route('ai-chat.conversations.messages.store', $empty), ['content' => '通常質問'])
            ->assertOk()->assertJsonPath('user_message.content', '通常質問')
            ->assertJsonPath('assistant_message.content', '通常回答')
            ->assertJsonMissingPath('assistant_message.model')
            ->assertJsonMissingPath('assistant_message.response_time_ms');
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_ai_failure_returns_saved_messages_and_keeps_history_edit_and_delete_available(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->actingAs($conversation->user);
        $this->fakeGemini(new GeminiResult(errorCode: 'upstream_http', model: 'hidden-failure-model', upstreamStatus: 503));
        $sendUrl = route('ai-chat.conversations.messages.store', $conversation);
        $showUrl = route('ai-chat.conversations.show', $conversation);

        $this->postJson($sendUrl, ['content' => '質問'])
            ->assertStatus(502)
            ->assertJsonPath('user_message.content', '質問')->assertJsonPath('assistant_message.status', 'error')
            ->assertJsonMissingPath('assistant_message.error_code')
            ->assertJsonMissingPath('assistant_message.upstream_status');
        $this->postJson($sendUrl, ['content' => '上限超過'])->assertStatus(429);
        $this->getJson($showUrl)->assertJsonCount(2, 'messages')
            ->assertJsonMissingPath('messages.1.model')->assertJsonMissingPath('messages.1.upstream_status');
        $this->get($showUrl)->assertOk()->assertSeeText('AI が応答できませんでした')
            ->assertDontSee('hidden-test-model')->assertDontSee('hidden-failure-model')->assertDontSee('upstream_http');

        $this->patch($showUrl, ['title' => '手動タイトル'])->assertRedirect($showUrl);
        $this->assertSame('手動タイトル', $conversation->fresh()->title);
        $this->delete($showUrl)->assertRedirect(route('ai-chat.index'));
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $conversation->user_id, 'send_count' => 1]);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_student_can_resend_the_same_question_after_a_temporary_gemini_error(): void
    {
        $this->freezeTime();
        config(['ai-chat.daily_limit' => 3]);
        $conversation = AiChatConversation::factory()->create();
        $this->actingAs($conversation->user);
        $sendUrl = route('ai-chat.conversations.messages.store', $conversation);
        $showUrl = route('ai-chat.conversations.show', $conversation);
        $question = '同じ質問';
        $usage = fn (): int => (int) AiChatDailyUsage::query()->where('user_id', $conversation->user_id)
            ->where('usage_date', now()->setTimezone('Asia/Tokyo')->toDateString())->value('send_count');

        Http::fakeSequence('https://generativelanguage.googleapis.com/v1beta/models/hidden-test-model:generateContent')
            ->push([], 503)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '再送後の回答']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 5],
            ]);

        $initialUsage = $usage();
        $this->assertSame(0, $initialUsage);
        $first = $this->postJson($sendUrl, ['content' => $question])
            ->assertStatus(502)
            ->assertJsonPath('user_message.content', $question)
            ->assertJsonPath('assistant_message.status', 'error');
        $firstQuestionId = $first->json('user_message.id');
        $firstErrorId = $first->json('assistant_message.id');
        $this->assertDatabaseHas('ai_chat_messages', ['id' => $firstQuestionId, 'content' => $question]);
        $this->assertDatabaseHas('ai_chat_messages', ['id' => $firstErrorId, 'status' => 'error', 'upstream_status' => 503]);
        $conversation->refresh();
        $this->assertNull($conversation->pending_response_id);
        $this->assertNull($conversation->processing_expires_at);
        $this->assertSame($initialUsage + 1, $usage());
        $this->getJson($showUrl)->assertOk()->assertJsonPath('can_send', true)->assertJsonCount(2, 'messages');
        Http::assertSentCount(1);

        $second = $this->postJson($sendUrl, ['content' => $question])
            ->assertOk()
            ->assertJsonPath('user_message.content', $question)
            ->assertJsonPath('assistant_message.content', '再送後の回答')
            ->assertJsonPath('assistant_message.status', 'completed');
        $messages = $conversation->messages()->orderBy('position')->get();
        $this->assertSame([
            $firstQuestionId,
            $firstErrorId,
            $second->json('user_message.id'),
            $second->json('assistant_message.id'),
        ], $messages->modelKeys());
        $this->assertSame([$question, '', $question, '再送後の回答'], $messages->pluck('content')->all());
        $this->assertSame(AiChatMessageStatus::Error, $messages[1]->status);
        $this->assertSame(503, $messages[1]->upstream_status);
        $this->assertSame(AiChatMessageStatus::Completed, $messages[3]->status);
        $this->assertSame(12, $messages[3]->input_tokens);
        $this->assertSame(5, $messages[3]->output_tokens);
        $conversation->refresh();
        $this->assertNull($conversation->pending_response_id);
        $this->assertNull($conversation->processing_expires_at);
        $this->assertSame($initialUsage + 2, $usage());
        $this->getJson($showUrl)->assertOk()->assertJsonPath('can_send', true)->assertJsonCount(4, 'messages');
        Http::assertSentCount(2);
    }

    public function test_invalid_input_and_processing_conflict_use_expected_status_codes(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->actingAs($conversation->user);
        $sendUrl = route('ai-chat.conversations.messages.store', $conversation);
        $showUrl = route('ai-chat.conversations.show', $conversation);
        $this->postJson($sendUrl, ['content' => '　 '])->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->post(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => '   '])
            ->assertSessionHasErrors('message');
        $this->patchJson($showUrl, ['title' => '　 '])->assertUnprocessable()->assertJsonValidationErrors('title');

        $pending = AiChatMessage::factory()->for($conversation, 'conversation')->create([
            'role' => AiChatMessageRole::Assistant,
            'status' => AiChatMessageStatus::Pending,
        ]);
        $conversation->update(['pending_response_id' => $pending->id, 'processing_expires_at' => now()->addMinute()]);
        $this->postJson($sendUrl, ['content' => '処理中'])->assertStatus(409);
        $this->deleteJson($showUrl)->assertStatus(409);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
    }

    public function test_message_length_boundary_accepts_2000_characters_and_rejects_2001(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $this->actingAs($conversation->user);
        $this->fakeGemini(new GeminiResult(content: '回答'));
        $url = route('ai-chat.conversations.messages.store', $conversation);
        $content = str_repeat('学', 2000);

        $this->postJson($url, ['content' => $content.'習'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');
        $this->assertDatabaseCount('ai_chat_messages', 0);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);

        $this->postJson($url, ['content' => $content])
            ->assertOk()
            ->assertJsonPath('user_message.content', $content);
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $conversation->user_id, 'send_count' => 1]);
    }

    #[TestWith(['　', 422])]
    #[TestWith(['質問', 429])]
    #[TestWith(['質問', 500])]
    public function test_rejected_first_widget_question_does_not_leave_a_conversation(string $question, int $status): void
    {
        if ($status === 429) {
            config(['ai-chat.daily_limit' => 0]);
        } elseif ($status === 500) {
            config(['ai-chat.system_prompt' => 'invalid template']);
        }

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldNotReceive('generate'));
        $this->actingAs(User::factory()->student()->inProgress()->create())
            ->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'message' => $question])
            ->assertStatus($status);
        $this->assertDatabaseCount('ai_chat_conversations', 0);
        $this->assertDatabaseCount('ai_chat_messages', 0);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
    }

    #[Group('external-api')]
    #[Group('gemini')]
    public function test_first_widget_question_is_persisted_when_gemini_fails(): void
    {
        $this->fakeGemini(new GeminiResult(errorCode: 'timeout'));
        $student = User::factory()->student()->inProgress()->create();
        $this->actingAs($student)
            ->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'message' => '最初の質問'])
            ->assertStatus(502)
            ->assertJsonPath('user_message.content', '最初の質問')
            ->assertJsonPath('assistant_message.status', 'error');

        $conversation = $student->aiChatConversations()->sole();
        $this->assertSame(['completed', 'error'], $conversation->messages->map(fn (AiChatMessage $message) => $message->status->value)->all());
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $student->id, 'send_count' => 1]);
    }

    public function test_widget_reuses_section_conversation_and_validates_restored_context(): void
    {
        config(['ai-chat.daily_limit' => 2]);
        $this->fakeGemini(new GeminiResult(content: '回答'));
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $section = Section::factory()->forChapter($chapter)->published()->create();
        $storeUrl = route('ai-chat.conversations.store');
        $payload = ['source' => 'widget', 'section_id' => $section->id];

        $this->actingAs($student);
        $id = $this->postJson($storeUrl, $payload + ['message' => '質問1'])
            ->assertCreated()->assertJsonPath('user_message.content', '質問1')
            ->assertJsonPath('assistant_message.content', '回答')
            ->assertJsonPath('conversation.breadcrumb_title', '質問1')->json('conversation.id');
        $this->postJson($storeUrl, $payload + ['message' => '質問2'])
            ->assertOk()->assertJsonPath('conversation.id', $id);
        $this->postJson($storeUrl, $payload + ['message' => '上限を超えた質問'])->assertStatus(429);
        $this->assertDatabaseCount('ai_chat_conversations', 1);

        $showUrl = route('ai-chat.conversations.show', $id);
        $this->getJson($showUrl.'?widget=1')->assertNotFound();
        $this->getJson($showUrl.'?widget=1&section_id='.$section->id)
            ->assertOk()->assertJsonPath('can_send', true)->assertJsonCount(4, 'messages')
            ->assertJsonPath('messages.0.content', '質問1')->assertJsonPath('messages.2.content', '質問2');

        $enrollment->update(['status' => 'failed']);
        $this->getJson($showUrl)->assertOk()->assertJsonPath('can_send', false);
        $this->postJson(route('ai-chat.conversations.messages.store', $id), ['content' => '質問'])->assertForbidden();
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $student->id, 'send_count' => 2]);
    }

    private function fakeGemini(GeminiResult $result): void
    {
        $this->instance(GeminiClient::class, new class($result) extends GeminiClient
        {
            public function __construct(private readonly GeminiResult $result) {}

            public function generate(array $payload): GeminiResult
            {
                return $this->result;
            }
        });
    }
}
