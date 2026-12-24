<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\ContentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\Section;
use App\Models\User;
use App\Services\AiChatSectionAccess;
use App\UseCases\AiChat\StoreAction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class AiChatSeeder extends Seeder
{
    public function run(StoreAction $store, AiChatSectionAccess $access): void
    {
        if (! app()->isLocal()) {
            return;
        }

        $student = User::query()
            ->where('email', 'student@certify-lms.test')
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress)
            ->first();

        if ($student === null) {
            return;
        }

        $certifications = $student->switchableEnrollments()->pluck('certification_id');
        $section = Section::query()
            ->where('status', ContentStatus::Published)
            ->whereHas('chapter.part', fn ($part) => $part->whereIn('certification_id', $certifications))
            ->with('chapter.part.certification')->lazyById(100)
            ->first(fn (Section $candidate): bool => $access->allows($student, $candidate));

        DB::transaction(function () use ($student, $section, $store): void {
            $general = $student->aiChatConversations()->firstOrCreate([
                'section_id' => null,
                'title' => 'サンプル：学習計画の相談',
            ]);
            if ($general->wasRecentlyCreated) {
                $this->seedPair($general, '学習計画はどのように立てればよいですか？', '学習範囲を分け、週ごとの目標と復習日を決めましょう。');
            }

            if ($section !== null) {
                $conversation = $store($student, $section, 'この教材を復習する方法を教えてください。');
                if ($conversation->wasRecentlyCreated) {
                    $this->seedPair($conversation, 'この教材を復習する方法を教えてください。', null);
                }
            }

            $student->aiChatConversations()->firstOrCreate([
                'section_id' => null,
                'title' => 'サンプル：メッセージのない相談',
            ]);
        });
    }

    private function seedPair(AiChatConversation $conversation, string $question, ?string $answer): void
    {
        $conversation->messages()->create([
            'position' => 1,
            'role' => AiChatMessageRole::User,
            'status' => AiChatMessageStatus::Completed,
            'content' => $question,
        ]);
        $conversation->messages()->create([
            'position' => 2,
            'role' => AiChatMessageRole::Assistant,
            'status' => $answer === null ? AiChatMessageStatus::Error : AiChatMessageStatus::Completed,
            'content' => $answer ?? '',
            'error_code' => $answer === null ? 'timeout' : null,
        ]);
        $conversation->update(['last_message_at' => now()]);
    }
}
