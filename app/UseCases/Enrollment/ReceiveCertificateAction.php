<?php

declare(strict_types=1);

namespace App\UseCases\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificatePdfException;
use App\Exceptions\Enrollment\CompletionNotEligibleException;
use App\Exceptions\Enrollment\EnrollmentNotLearningException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Services\CertificatePdfService;
use App\Services\CompletionEligibilityService;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Certificate\IssueAction as IssueCertificateAction;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;

/**
 * 受講生本人の修了証受領。HTTP の本人認可は EnrollmentPolicy に委譲する。
 */
final class ReceiveCertificateAction
{
    public function __construct(
        private readonly CompletionEligibilityService $eligibility,
        private readonly EnrollmentStatusChangeService $statusChanger,
        private readonly IssueCertificateAction $issueCertificate,
        private readonly CertificatePdfService $pdfService,
    ) {}

    public function __invoke(Enrollment $enrollment): Certificate
    {
        $connection = $enrollment->getConnection();
        $initialLevel = $connection->transactionLevel();
        $connection->beginTransaction();
        $pdo = $connection->getPdo();
        $certificate = null;

        try {
            $lockedEnrollment = $enrollment->newQuery()->lockForUpdate()->findOrFail($enrollment->getKey());
            $certificate = $this->issue($lockedEnrollment);
            $this->pdfService->store($certificate);
        } catch (Throwable $exception) {
            $rolledBack = $this->rollback($connection, $pdo, $initialLevel);
            if (! $rolledBack) {
                $this->resetEndedTransaction($connection, $pdo, $initialLevel);
            }

            if ($exception instanceof CertificatePdfException) {
                if (! $rolledBack) {
                    throw new RuntimeException('Could not confirm rollback of certificate receipt.', 0, $exception);
                }

                if ($certificate !== null && $exception->mayHaveWrittenFile()) {
                    $this->deleteFailedPdf($certificate);
                }
            }

            throw $exception;
        }

        // Laravel can throw from a commit callback even after PDO has committed.
        try {
            $connection->commit();
        } catch (Throwable $exception) {
            if ($this->rollback($connection, $pdo, $initialLevel)) {
                $this->deleteFailedPdf($certificate);

                throw new RuntimeException('Certificate receipt failed before commit.', 0, $exception);
            }

            $this->resetEndedTransaction($connection, $pdo, $initialLevel);

            if ($initialLevel === 0 && $this->isCommitted($connection, $certificate)) {
                $this->reportFailure($exception);

                return $certificate;
            }

            // A missing row does not establish that the write was rolled back.
            throw new RuntimeException('Could not confirm commit of certificate receipt.', 0, $exception);
        }

        return $certificate;
    }

    private function issue(Enrollment $enrollment): Certificate
    {
        if ($enrollment->status !== EnrollmentStatus::Learning) {
            throw new EnrollmentNotLearningException;
        }

        if (! $this->eligibility->isEligible($enrollment)) {
            throw new CompletionNotEligibleException;
        }

        $enrollment->update([
            'status' => EnrollmentStatus::Passed->value,
            'passed_at' => now(),
        ]);

        $this->statusChanger->recordStatusChange(
            $enrollment,
            fromStatus: EnrollmentStatus::Learning,
            toStatus: EnrollmentStatus::Passed,
            changedBy: $enrollment->user,
            reason: '受講生による修了証受領',
        );

        return ($this->issueCertificate)($enrollment);
    }

    private function rollback(Connection $connection, PDO $pdo, int $initialLevel): bool
    {
        try {
            // A no-op Laravel rollback is not proof of a database rollback.
            if ($connection->getRawPdo() !== $pdo
                || $connection->transactionLevel() <= $initialLevel
                || ! $pdo->inTransaction()) {
                return false;
            }

            $connection->rollBack($initialLevel);

            return true;
        } catch (Throwable $exception) {
            $this->reportFailure($exception);

            return false;
        }
    }

    private function resetEndedTransaction(Connection $connection, PDO $pdo, int $initialLevel): void
    {
        try {
            if ($initialLevel === 0
                && $connection->transactionLevel() > 0
                && $connection->getRawPdo() === $pdo
                && ! $pdo->inTransaction()) {
                // Clear Laravel's bookkeeping after PDO ended, without inferring a rollback.
                $connection->rollBack(0);
            }
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }
    }

    private function isCommitted(Connection $connection, Certificate $certificate): bool
    {
        try {
            $pdo = $connection->getPdo();
            if (! $pdo instanceof PDO || $pdo->inTransaction()) {
                return false;
            }

            return $connection->table($certificate->getTable())
                ->useWritePdo()
                ->where('id', $certificate->id)
                ->where('enrollment_id', $certificate->enrollment_id)
                ->where('pdf_path', $certificate->pdf_path)
                ->exists();
        } catch (Throwable $exception) {
            $this->reportFailure($exception);

            return false;
        }
    }

    private function deleteFailedPdf(Certificate $certificate): void
    {
        try {
            $this->pdfService->delete($certificate->pdf_path);
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }
    }

    private function reportFailure(Throwable $exception): void
    {
        // A failing reporter must not replace the receipt failure or change a confirmed success.
        rescue(fn () => report($exception), report: false);
    }
}
