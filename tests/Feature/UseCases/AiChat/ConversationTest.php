<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\AiChat;

use App\Enums\AiChatContextType;
use App\Models\AiChatConversation;
use App\Models\AiChatDailyUsage;
use App\Models\AiChatMessage;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use App\UseCases\AiChat\DestroyAction;
use App\UseCases\AiChat\IndexAction;
use App\UseCases\AiChat\ShowAction;
use App\UseCases\AiChat\StoreAction;
use App\UseCases\AiChat\UpdateAction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_section_conversation_is_created_and_resumed(): void
    {
        [$user, $section, $enrollment] = $this->sectionFixture();
        $store = app(StoreAction::class);
        $question = str_repeat('学', 31);
        $conversation = $store($user, $section, $question);

        $this->assertSame($enrollment->id, $conversation->enrollment_id);
        $this->assertSame(AiChatContextType::Section, $conversation->context_type);
        $this->assertSame(str_repeat('学', 30), $conversation->title);
        $this->assertSame($conversation->id, $store($user, $section)->id);
        $this->assertDatabaseCount('ai_chat_conversations', 1);
    }

    public function test_database_prevents_duplicate_section_conversations(): void
    {
        [$user, $section] = $this->sectionFixture();
        app(StoreAction::class)($user, $section);

        $this->expectException(UniqueConstraintViolationException::class);
        $user->aiChatConversations()->create([
            'section_id' => $section->id,
            'context_type' => AiChatContextType::Section,
            'title' => '重複',
        ]);
    }

    public function test_non_section_conversations_can_be_created_more_than_once(): void
    {
        [$user, , $enrollment] = $this->sectionFixture();
        $user->update(['default_enrollment_id' => $enrollment->id]);
        $store = app(StoreAction::class);

        $first = $store($user);
        $second = $store($user);

        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($first->section_id);
        $this->assertSame($enrollment->id, $first->enrollment_id);
        $this->assertSame(AiChatContextType::Certification, $first->context_type);
        $this->assertSame('新規相談', $first->title);
    }

    public function test_student_cannot_attach_a_section_without_enrollment(): void
    {
        [, $section] = $this->sectionFixture();

        try {
            app(StoreAction::class)(User::factory()->student()->inProgress()->create(), $section);
            $this->fail('Expected a forbidden response.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('ai_chat_conversations', 0);
    }

    public function test_non_owner_is_forbidden_from_viewing_updating_or_deleting(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $other = User::factory()->student()->inProgress()->create();

        foreach ([
            fn () => app(ShowAction::class)($other, $conversation),
            fn () => app(UpdateAction::class)($other, $conversation, '変更'),
            fn () => app(DestroyAction::class)($other, $conversation),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected a forbidden response.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        $this->assertFalse($other->can('sendMessage', $conversation));
        $this->assertModelExists($conversation);
    }

    public function test_manual_title_update_preserves_last_message_time(): void
    {
        $conversation = AiChatConversation::factory()->create(['last_message_at' => now()->subDay()->startOfSecond()]);
        $updated = app(UpdateAction::class)($conversation->user, $conversation, '　変更後 ');

        $this->assertSame('変更後', $updated->title);
        $this->assertTrue($updated->title_manually_edited);
        $this->assertTrue($updated->last_message_at->equalTo($conversation->last_message_at));
    }

    public function test_whitespace_only_title_is_rejected(): void
    {
        $conversation = AiChatConversation::factory()->create();

        $this->expectException(ValidationException::class);
        app(UpdateAction::class)($conversation->user, $conversation, "　 \t");
    }

    public function test_deleting_conversation_deletes_messages_but_preserves_usage_and_allows_recreation(): void
    {
        [$user, $section] = $this->sectionFixture();
        $store = app(StoreAction::class);
        $conversation = $store($user, $section);
        $message = AiChatMessage::factory()->for($conversation, 'conversation')->create();
        $usage = AiChatDailyUsage::factory()->for($user)->create(['send_count' => 1]);

        app(DestroyAction::class)($user, $conversation);

        $this->assertModelMissing($conversation);
        $this->assertModelMissing($message);
        $this->assertSame(1, $usage->fresh()->send_count);
        $this->assertNotSame($conversation->id, $store($user, $section)->id);
    }

    public function test_active_response_prevents_deletion(): void
    {
        $conversation = AiChatConversation::factory()->create();
        $message = AiChatMessage::factory()->for($conversation, 'conversation')->create();
        $conversation->update([
            'pending_response_id' => $message->id,
            'processing_expires_at' => now()->addMinute(),
        ]);

        try {
            app(DestroyAction::class)($conversation->user, $conversation);
            $this->fail('Expected a conflict response.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertModelExists($conversation);
    }

    public function test_section_deletion_preserves_history_but_prevents_new_messages(): void
    {
        [$user, $section] = $this->sectionFixture();
        $conversation = app(StoreAction::class)($user, $section);
        $later = AiChatMessage::factory()->for($conversation, 'conversation')->create(['position' => 2]);
        $first = AiChatMessage::factory()->for($conversation, 'conversation')->create(['position' => 1]);

        $section->delete();

        $history = app(ShowAction::class)($user, $conversation->fresh());
        $this->assertNull($history->section_id);
        $this->assertSame(AiChatContextType::Section, $history->context_type);
        $this->assertSame([$first->id, $later->id], $history->messages->modelKeys());
        $this->assertFalse($user->can('sendMessage', $history));
        $this->assertTrue($user->can('delete', $history));
    }

    public function test_message_serialization_excludes_operational_metadata(): void
    {
        $message = AiChatMessage::factory()->make([
            'model' => 'example-model',
            'input_tokens' => 12,
            'output_tokens' => 4,
            'response_time_ms' => 20,
            'error_code' => 'example-error',
            'upstream_status' => 429,
        ]);

        $data = $message->toArray();

        $this->assertArrayHasKey('content', $data);
        foreach (['model', 'input_tokens', 'output_tokens', 'response_time_ms', 'error_code', 'upstream_status'] as $attribute) {
            $this->assertArrayNotHasKey($attribute, $data);
        }
    }

    public function test_history_uses_creation_date_for_empty_conversations_and_only_lists_owner_rows(): void
    {
        $user = User::factory()->student()->inProgress()->create();
        AiChatConversation::factory()->for($user)->count(30)->create([
            'last_message_at' => now()->subDays(2),
        ]);
        $empty = AiChatConversation::factory()->for($user)->create([
            'created_at' => now()->subDay(),
        ]);
        AiChatConversation::factory()->create();

        $history = app(IndexAction::class)($user);

        $this->assertCount(30, $history);
        $this->assertSame($empty->id, $history->first()->id);
        $this->assertSame([$user->id], $history->pluck('user_id')->unique()->values()->all());
    }

    /** @return array{User, Section, Enrollment} */
    private function sectionFixture(): array
    {
        $user = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($user)->for($certification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $section = Section::factory()->forChapter($chapter)->published()->create();

        return [$user, $section, $enrollment];
    }
}
