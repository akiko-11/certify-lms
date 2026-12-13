<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Dashboard;

use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\Part;
use App\Models\Plan;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Models\User;
use App\Services\EnrollmentStatsService;
use App\UseCases\Dashboard\ViewModels\StudentEnrollmentCard;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('dashboard.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_admin_user_sees_admin_dashboard_blade(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();

        $response = $this->actingAs($admin)->get(route('dashboard.index'));

        $response->assertOk();
        $response->assertViewIs('dashboard.admin');
    }

    public function test_coach_user_sees_coach_dashboard_blade(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $response = $this->actingAs($coach)->get(route('dashboard.index'));

        $response->assertOk();
        $response->assertViewIs('dashboard.coach');
    }

    public function test_student_user_sees_student_dashboard_blade(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $response = $this->actingAs($student)->get(route('dashboard.index'));

        $response->assertOk();
        $response->assertViewIs('dashboard.student');
    }

    public function test_student_dashboard_displays_rounded_and_zero_progress(): void
    {
        $plan = Plan::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $emptyCertification = Certification::factory()->published()->create();
        $emptyEnrollment = Enrollment::factory()->for($student)->for($emptyCertification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $sections = Section::factory()->forChapter($chapter)->published()->count(201)->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($sections->first())->create();

        $response = $this->actingAs($student)->get(route('dashboard.index'));

        $response->assertOk()->assertViewIs('dashboard.student');
        $cards = $response->viewData('viewModel')->enrollmentCards;
        $this->assertCount(2, $cards);

        foreach ([[$enrollment, 0.005, '1%'], [$emptyEnrollment, 0.0, '0%']] as [$target, $ratio, $percent]) {
            $card = $cards->firstWhere('enrollmentId', $target->id);
            $this->assertInstanceOf(StudentEnrollmentCard::class, $card);
            $this->assertSame($ratio, $card->progressRatio);

            $html = $this->enrollmentCardHtml($response->getContent(), $target);
            $this->assertMatchesRegularExpression('/>\s*'.preg_quote($percent, '/').'\s*</', $html);
            $this->assertStringContainsString('style="width: '.$percent.'"', $html);
        }
    }

    public function test_student_dashboard_hides_progress_when_batch_query_throws(): void
    {
        $plan = Plan::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();

        $injected = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$injected): void {
            if ($injected || ! str_contains($query, 'enrollments.id AS enrollment_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done')) {
                return;
            }

            $injected = true;

            throw new \RuntimeException('Student dashboard progress query failed');
        });

        $response = $this->actingAs($student)->get(route('dashboard.index'));

        $this->assertTrue($injected, '受講登録別の進捗集計SELECTに例外を注入したこと');
        $response->assertOk()->assertViewIs('dashboard.student');
        $card = $response->viewData('viewModel')->enrollmentCards->firstWhere('enrollmentId', $enrollment->id);
        $this->assertInstanceOf(StudentEnrollmentCard::class, $card);
        $this->assertNull($card->progressRatio);

        $html = $this->enrollmentCardHtml($response->getContent(), $enrollment);
        $this->assertStringContainsString('進捗を取得できませんでした。', $html);
        $this->assertStringNotContainsString('style="width:', $html);
    }

    public function test_graduated_student_sees_graduated_dashboard_blade(): void
    {
        $graduated = User::factory()->student()->graduated()->create();

        $response = $this->actingAs($graduated)->get(route('dashboard.index'));

        $response->assertOk();
        $response->assertViewIs('dashboard.graduated');
    }

    public function test_student_dashboard_renders_resume_card_with_last_viewed_section(): void
    {
        // Arrange: 学習中資格 + 公開 Section + 直近の学習履歴
        $plan = Plan::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->learning()->create();
        $part = Part::factory()->forCertification($cert)->published()->create(['order' => 1]);
        $chapter = Chapter::factory()->forPart($part)->published()->create(['order' => 1]);
        $section = Section::factory()->forChapter($chapter)->published()->create([
            'order' => 1,
            'title' => '前回見たセクション',
        ]);
        LearningSession::factory()->forEnrollment($enrollment)->forSection($section)->create([
            'started_at' => now()->subMinutes(5),
        ]);

        // Act
        $response = $this->actingAs($student)->get(route('dashboard.index'));

        // Assert: 前回の続きカードが最後に開いた Section へのリンクとして描画される
        $response->assertOk();
        $response->assertSee('前回の続き');
        $response->assertSee('前回見たセクション');
        $response->assertSee(route('learning.sections.show', $section->id));
    }

    public function test_student_dashboard_passed_section_links_to_enrollment_review(): void
    {
        // Arrange: 修了済資格 + 発行済み修了証
        $plan = Plan::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $cert = Certification::factory()->published()->create(['name' => '基本情報技術者']);
        $enrollment = Enrollment::factory()->for($student)->for($cert)->passed()->create([
            'passed_at' => now()->subDay(),
        ]);
        Certificate::factory()->for($student)->for($enrollment)->for($cert)->create();

        // Act
        $response = $this->actingAs($student)->get(route('dashboard.index'));

        // Assert: 修了済セクションが 資格名→受講登録詳細 / 復習→教材 の導線を描画
        $response->assertOk();
        $response->assertSee(route('enrollments.show', $enrollment->id));
        $response->assertSee(route('learning.enrollments.show', $enrollment->id));
    }

    public function test_admin_dashboard_renders_even_when_kpi_service_throws(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();

        $mock = Mockery::mock(EnrollmentStatsService::class);
        $mock->shouldReceive('adminKpi')->andThrow(new \RuntimeException('boom'));
        $mock->shouldReceive('completionRateByCertification')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(EnrollmentStatsService::class, $mock);

        $response = $this->actingAs($admin)->get(route('dashboard.index'));

        $response->assertOk();
        $response->assertViewIs('dashboard.admin');
        $response->assertSee('まずはプランを作成してユーザーを招待してください');
    }

    private function enrollmentCardHtml(string $html, Enrollment $enrollment): string
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $url = route('enrollments.show', $enrollment);
        $cards = $xpath->query("//article[header//a[@href='{$url}']]");

        $this->assertCount(1, $cards);

        return $document->saveHTML($cards->item(0));
    }
}
