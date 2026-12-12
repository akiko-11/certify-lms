<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MockExam;

use App\Models\Certification;
use App\Models\MockExam;
use App\Models\MockExamQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MockExamIndexDisplayComparisonTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_display_is_unchanged(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        // 20件を超える模試を作成
        for ($i = 21; $i >= 1; $i--) {
            $exam = MockExam::factory()
                ->forCertification($certification)
                ->create([
                    'title' => sprintf('確認用模試-%02d', $i),
                    'order' => $i,
                    'created_by_user_id' => $admin->id,
                    'updated_by_user_id' => $admin->id,
                ]);

            if ($i === 1) {
                MockExamQuestion::factory()
                    ->forMockExam($exam)
                    ->create();
            }
        }

        // 比較対象の情報
        $snapshot = fn (MockExam $exam) => [
            'id' => $exam->id,
            'title' => $exam->title,
            'certification' => $exam->certification->name,
            'created_by' => $exam->createdBy?->name,
            'updated_by' => $exam->updatedBy?->name,
            'question_count' => $exam->mock_exam_questions_count ?? 0,
            'passing_score' => $exam->passing_score,
            'is_published' => $exam->is_published,
        ];

        foreach ([1, 2] as $page) {
            // 修正前の取得方式
            $before = MockExam::query()
                ->orderBy('certification_id')
                ->orderBy('order')
                ->orderByDesc('updated_at')
                ->paginate(20, ['*'], 'page', $page);

            // 修正後の一覧画面
            $response = $this->actingAs($admin)
                ->get(route('admin.mock-exams.index', [
                    'page' => $page,
                ]));

            $response->assertOk();

            $after = $response->viewData('mockExams');

            // 表示値と並び順の比較
            $this->assertSame(
                $before->getCollection()->map($snapshot)->all(),
                $after->getCollection()->map($snapshot)->all(),
            );

            // ページネーションの比較
            $this->assertSame($before->total(), $after->total());
            $this->assertSame($before->perPage(), $after->perPage());
            $this->assertSame($before->currentPage(), $after->currentPage());
            $this->assertSame($before->lastPage(), $after->lastPage());

            $response->assertSeeInOrder(
                $before->getCollection()->pluck('title')->all()
            );
        }
    }
}
