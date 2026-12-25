<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MockExam;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class SubmissionFormRecoveryTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['admin.users.index', '有効なステータスを選択してください。'])]
    #[TestWith(['admin.certifications.index', '有効なステータスを選択してください。'])]
    #[TestWith(['qa-board.index', '解決状態の指定が正しくありません。'])]
    public function test_invalid_filter_renders_an_error_and_keeps_valid_search_conditions(
        string $routeName,
        string $message,
    ): void {
        $user = $routeName === 'qa-board.index'
            ? User::factory()->student()->inProgress()->create()
            : User::factory()->admin()->create();
        $query = ['keyword' => '保持する検索語'];
        $destination = route($routeName, $query);

        $this->actingAs($user)->get(route($routeName, $query + ['status' => ['不正な配列']]))
            ->assertRedirect($destination)
            ->assertSessionHasErrors(['status' => $message]);

        $this->get($destination)->assertOk()->assertSeeText($message)
            ->assertSee('value="保持する検索語"', false)
            ->assertDontSee('不正な配列');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_mock_exam_form_keeps_the_title_without_restoring_an_array(bool $editing): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $exam = $editing ? MockExam::factory()->forCertification($certification)->create() : null;
        $form = $editing ? route('admin.mock-exams.edit', $exam) : route('admin.mock-exams.create');
        $endpoint = $editing ? route('admin.mock-exams.update', $exam) : route('admin.mock-exams.store');
        $payload = ['title' => '復元する模試名', 'order' => '1', 'passing_score' => ['不正な配列']];
        if (! $editing) {
            $payload['certification_id'] = $certification->id;
        }

        $this->actingAs($admin)->from($form)->call($editing ? 'PUT' : 'POST', $endpoint, $payload)
            ->assertRedirect($form)->assertSessionHasErrors('passing_score')
            ->assertSessionMissing('_old_input.passing_score');
        $this->get($form)->assertOk()->assertSee('value="復元する模試名"', false)
            ->assertSee('id="passing_score-error"', false)->assertDontSee('不正な配列');
        $this->assertDatabaseCount('mock_exams', $editing ? 1 : 0);
        if ($exam !== null) {
            $this->assertSame($exam->title, $exam->fresh()->title);
            $this->assertSame($exam->passing_score, $exam->fresh()->passing_score);
        }
    }

    public function test_exam_date_form_uses_the_saved_date_after_rejecting_an_array(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $date = now()->addMonth()->toDateString();
        $enrollment = Enrollment::factory()->for($student)->learning()->create(['exam_date' => $date]);
        $form = route('enrollments.show', $enrollment);

        $this->actingAs($student)->from($form)->patch(route('enrollments.updateExamDate', $enrollment), [
            'exam_date' => ['不正な配列'],
        ])->assertRedirect($form)->assertSessionHasErrors('exam_date');
        $this->get($form)->assertOk()->assertSee('id="exam_date-error"', false)
            ->assertSee('value="'.$date.'"', false)->assertDontSee('不正な配列');
        $this->assertSame($date, $enrollment->fresh()->exam_date->toDateString());
    }

    public function test_meeting_forms_render_after_rejecting_arrays(): void
    {
        $this->withoutVite();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        $form = route('meetings.create', $enrollment);
        $scheduledAt = now()->addDay()->startOfHour()->format('Y-m-d\TH:i:s');

        $this->actingAs($student)->from($form)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt,
            'topic' => ['不正な配列'],
        ])->assertRedirect($form)->assertSessionHasErrors('topic');
        $this->get($form)->assertOk()->assertSee('id="topic-error"', false)
            ->assertSee('value="'.$scheduledAt.'"', false)->assertDontSee('不正な配列');
        $this->from($form)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => ['不正な配列'],
            'topic' => '復元する相談内容',
        ])->assertRedirect($form)->assertSessionHasErrors('scheduled_at');
        $this->get($form)->assertOk()->assertSee('id="scheduled_at-error"', false)
            ->assertSee('復元する相談内容')->assertDontSee('不正な配列');
        $this->assertDatabaseCount('meetings', 0);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);

        $meeting = Meeting::factory()->completed()->forStudent($student)->create();
        $detail = route('meetings.show', $meeting);
        $this->actingAs($meeting->coach)->from($detail)->put(route('coach.meetings.memo', $meeting), [
            'body' => ['不正な配列'],
        ])->assertRedirect($detail)->assertSessionHasErrors('body');
        $this->get($detail)->assertOk()->assertSee('id="body-error"', false)
            ->assertDontSee('不正な配列');
        $this->assertDatabaseMissing('meeting_memos', ['meeting_id' => $meeting->id]);
    }
}
