<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificatePdfException;
use App\Exceptions\Enrollment\CompletionNotEligibleException;
use App\Exceptions\Enrollment\EnrollmentNotLearningException;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\CertificatePdfService;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 受講生による「修了証を受け取る」自己発火 Action のロジックを直接検証する。
 * Controller 経由の認可は別途 EnrollmentControllerTest で検証する。
 */
class ReceiveCertificateActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_successfully_issues_certificate_and_records_status_log_when_all_published_exams_passed(): void
    {
        $disk = Storage::fake('private');
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam = MockExam::factory()->for($certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);

        $certificate = app(ReceiveCertificateAction::class)($enrollment);

        $this->assertSame($enrollment->id, $certificate->enrollment_id);
        $this->assertSame($student->id, $certificate->user_id);
        $this->assertDatabaseCount('certificates', 1);
        $disk->assertExists($certificate->pdf_path);
        $this->assertDatabaseHas('enrollments', [
            'id' => $enrollment->id,
            'status' => EnrollmentStatus::Passed->value,
        ]);
        $this->assertNotNull($enrollment->refresh()->passed_at);
        $this->assertDatabaseHas('enrollment_status_logs', [
            'enrollment_id' => $enrollment->id,
            'from_status' => EnrollmentStatus::Learning->value,
            'to_status' => EnrollmentStatus::Passed->value,
            'changed_by_user_id' => $student->id,
            'changed_reason' => '受講生による修了証受領',
        ]);
    }

    public function test_throws_when_not_eligible_due_to_unpassed_exam(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam1 = MockExam::factory()->for($certification)->create(['is_published' => true]);
        $exam2 = MockExam::factory()->for($certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam1)->create(['pass' => true]);
        // exam2 は合格してない

        $this->mock(CertificatePdfService::class)->shouldNotReceive('store');

        try {
            app(ReceiveCertificateAction::class)($enrollment);
            $this->fail('Expected the existing eligibility guard.');
        } catch (CompletionNotEligibleException) {
            $this->assertSame(EnrollmentStatus::Learning, $enrollment->refresh()->status);
            $this->assertDatabaseCount('certificates', 0);
        }
    }

    public function test_throws_when_enrollment_status_is_already_passed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->passed()->create();

        $this->expectException(EnrollmentNotLearningException::class);

        app(ReceiveCertificateAction::class)($enrollment);
    }

    public function test_throws_when_enrollment_status_is_failed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->failed()->create();

        $this->expectException(EnrollmentNotLearningException::class);

        app(ReceiveCertificateAction::class)($enrollment);
    }

    public function test_no_certificate_is_created_when_published_exam_count_is_zero(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        // 公開模試 0 件 → eligibility false

        try {
            app(ReceiveCertificateAction::class)($enrollment);
            $this->fail('CompletionNotEligibleException が throw されるはず');
        } catch (CompletionNotEligibleException) {
            // 期待通り
        }

        $this->assertDatabaseCount('certificates', 0);
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->refresh()->status);
    }

    public function test_stale_learning_model_is_rejected_after_the_first_receipt_without_regenerating(): void
    {
        $disk = Storage::fake('private');
        $enrollment = $this->eligibleEnrollment();
        $staleEnrollment = $enrollment->fresh();
        app(ReceiveCertificateAction::class)($enrollment);

        $this->mock(CertificatePdfService::class)->shouldNotReceive('store');
        $action = app(ReceiveCertificateAction::class);

        try {
            $action($staleEnrollment);
            $this->fail('Expected the current enrollment status to reject the second receipt.');
        } catch (EnrollmentNotLearningException) {
            $this->assertDatabaseCount('certificates', 1);
            $this->assertCount(1, $disk->allFiles('certificates'));
        }
    }

    #[DataProvider('pdfFailures')]
    public function test_pdf_failure_rolls_back_receipt_and_only_compensates_its_own_write(
        string $operation,
        bool $cleanupFails,
    ): void {
        $disk = Storage::fake('private');
        $disk->put('certificates/other.pdf', 'other');
        $enrollment = $this->eligibleEnrollment();
        $connection = $enrollment->getConnection();
        $outerLevel = $connection->transactionLevel();
        $this->assertGreaterThan(0, $outerLevel);
        $learning = LearningSession::factory()->forEnrollment($enrollment)->create()->refresh();
        $examSession = MockExamSession::query()->where('enrollment_id', $enrollment->id)->sole();
        $history = $enrollment->statusLogs()->count();
        $originalPassedAt = $enrollment->getRawOriginal('passed_at');
        $failure = new CertificatePdfException($operation);
        $path = null;
        $service = $this->partialMock(CertificatePdfService::class);
        $service->shouldReceive('store')->once()->andReturnUsing(
            function (Certificate $certificate) use ($disk, $failure, &$path): never {
                $path = $certificate->pdf_path;
                if ($failure->operation !== CertificatePdfException::GENERATION) {
                    $disk->put($path, 'original or partial');
                }

                throw $failure;
            },
        );

        if ($cleanupFails) {
            $service->shouldReceive('delete')->once()
                ->withArgs(function (string $deletedPath) use (&$path): bool {
                    return $deletedPath === $path;
                })
                ->andThrow(new CertificatePdfException(CertificatePdfException::DELETION));
        } elseif (! $failure->mayHaveWrittenFile()) {
            $service->shouldNotReceive('delete');
        }

        try {
            app(ReceiveCertificateAction::class)($enrollment);
            $this->fail('Expected the original PDF failure.');
        } catch (CertificatePdfException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($outerLevel, $connection->transactionLevel());
        $this->assertTrue($connection->getPdo()->inTransaction());
        $this->assertNotNull($path);
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->refresh()->status);
        $this->assertSame($originalPassedAt, $enrollment->getRawOriginal('passed_at'));
        $this->assertSame($history, $enrollment->statusLogs()->count());
        $this->assertDatabaseCount('certificates', 0);
        $this->assertSame($learning->getAttributes(), $learning->fresh()->getAttributes());
        $this->assertSame($examSession->getAttributes(), $examSession->fresh()->getAttributes());
        $this->assertSame('other', $disk->get('certificates/other.pdf'));

        if ($cleanupFails || $operation === CertificatePdfException::COLLISION) {
            $this->assertSame('original or partial', $disk->get($path));
        } else {
            $disk->assertMissing($path);
        }

        $this->app->forgetInstance(CertificatePdfService::class);
        $certificate = app(ReceiveCertificateAction::class)($enrollment);
        $this->assertNotSame($path, $certificate->pdf_path);
        $disk->assertExists($certificate->pdf_path);
    }

    public static function pdfFailures(): array
    {
        return [
            'generation' => [CertificatePdfException::GENERATION, false],
            'existing file' => [CertificatePdfException::COLLISION, false],
            'partial file' => [CertificatePdfException::STORAGE_WRITE, false],
            'cleanup failure' => [CertificatePdfException::STORAGE_WRITE, true],
        ];
    }

    private function eligibleEnrollment(): Enrollment
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $exam = MockExam::factory()->for($enrollment->certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);

        return $enrollment;
    }
}
