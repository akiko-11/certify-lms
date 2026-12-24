<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Services\CertificatePdfService;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReceiveCertificateConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_a_waiting_receipt_rechecks_status_and_preserves_the_first_pdf(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $exam = MockExam::factory()->for($enrollment->certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);
        $this->assertSame(0, DB::transactionLevel());

        $worker = new Process([
            PHP_BINARY,
            '-r',
            'require "vendor/autoload.php"; (new Tests\Support\CertificateReceiptWorker)->run($argv[1]);',
            $enrollment->id,
        ], base_path(), [
            'APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'MAIL_MAILER' => 'array',
            'SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array',
        ], timeout: 18);

        // Use the real private disk inside the suite's shared temporary storage.
        $disk = Storage::disk('private');
        $filesBefore = $disk->allFiles('certificates');
        $pdfService = app(CertificatePdfService::class);
        $expectedContents = null;
        $this->partialMock(CertificatePdfService::class)->shouldReceive('store')->once()
            ->andReturnUsing(function (Certificate $certificate) use ($pdfService, $disk, $worker, $enrollment, &$expectedContents): void {
                $pdfService->store($certificate);
                $expectedContents = $disk->get($certificate->pdf_path);
                $worker->start();
                $this->waitForEnrollmentLock($worker, $enrollment->id);
            });

        try {
            $certificate = app(ReceiveCertificateAction::class)($enrollment);
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().' '.$worker->getOutput());
            $this->assertStringContainsString("before=learning\n", $worker->getOutput());
            $this->assertStringContainsString("conflict=409\n", $worker->getOutput());
            $this->assertSame(EnrollmentStatus::Passed, $enrollment->fresh()->status);
            $this->assertDatabaseCount('certificates', 1);
            $this->assertSame(1, $enrollment->statusLogs()->where('to_status', EnrollmentStatus::Passed->value)->count());
            $this->assertEqualsCanonicalizing([...$filesBefore, $certificate->pdf_path], $disk->allFiles('certificates'));
            $this->assertStringStartsWith('%PDF-', $expectedContents);
            $this->assertSame($expectedContents, $disk->get($certificate->pdf_path));
        } finally {
            DB::rollBack(0);
            $worker->stop(1);
        }
    }

    private function waitForEnrollmentLock(Process $worker, string $enrollmentId): void
    {
        $parentId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $deadline = hrtime(true) + 5_000_000_000;

        do {
            if (! $worker->isRunning()) {
                $this->fail($worker->getErrorOutput().' '.$worker->getOutput());
            }

            if (preg_match('/^connection=(\d+)$/m', $worker->getOutput(), $identity)) {
                $workerId = (int) $identity[1];
                foreach (DB::select('SHOW FULL PROCESSLIST') as $session) {
                    $sql = $session->Info ?? '';
                    if ((int) $session->Id === $workerId
                        && $session->db === 'testing'
                        && str_contains($sql, 'from `enrollments`')
                        && str_contains($sql, $enrollmentId)
                        && str_ends_with($sql, 'for update')
                        && (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_current_waits'")->Value > 0) {
                        $this->assertNotSame($parentId, $workerId);

                        return;
                    }
                }
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        $this->fail('The independent receipt did not reach the locked enrollment before the first commit.');
    }
}
