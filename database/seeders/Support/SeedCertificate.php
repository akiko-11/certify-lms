<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use App\Exceptions\Certification\CertificatePdfException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Services\CertificatePdfService;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Seeds one new passed enrollment, its history, and its certificate as a unit.
 */
final class SeedCertificate
{
    public function __construct(private readonly CertificatePdfService $pdfService) {}

    /** @param Closure(): Enrollment $createEnrollment */
    public function forNewEnrollment(Closure $createEnrollment): Enrollment
    {
        $connection = DB::connection();
        $initialLevel = $connection->transactionLevel();
        $connection->beginTransaction();
        $pdo = $connection->getPdo();
        $certificate = null;
        $saved = false;

        try {
            $enrollment = $createEnrollment();
            $certificate = Certificate::factory()->forEnrollment($enrollment)->create([
                'issued_at' => $enrollment->passed_at ?? now(),
            ]);

            $this->pdfService->store($certificate);
            $saved = true;
            $connection->commit();

            return $enrollment;
        } catch (Throwable $failure) {
            try {
                // An exception alone does not establish rollback, including exceptions after PDO commit.
                if ($connection->getRawPdo() === $pdo
                    && $connection->transactionLevel() > $initialLevel
                    && $pdo->inTransaction()) {
                    $connection->rollBack($initialLevel);

                    if ($certificate !== null && ($saved
                        || ($failure instanceof CertificatePdfException && $failure->mayHaveWrittenFile()))) {
                        $this->pdfService->delete($certificate->pdf_path);
                    }
                } else {
                    rescue(fn () => report($failure), report: false);
                }
            } catch (Throwable $cleanupFailure) {
                rescue(fn () => report($cleanupFailure), report: false);
            }

            try {
                if ($initialLevel === 0
                    && $connection->transactionLevel() > 0
                    && $connection->getRawPdo() === $pdo
                    && ! $pdo->inTransaction()) {
                    // Reset Laravel's bookkeeping without treating this as a confirmed rollback.
                    $connection->rollBack(0);
                }
            } catch (Throwable $cleanupFailure) {
                rescue(fn () => report($cleanupFailure), report: false);
            }

            throw $failure;
        }
    }
}
