<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\Enrollment\EnrollmentNotLearningException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Services\CertificatePdfService;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\CreatesApplication;

final class CertificateReceiptWorker
{
    use CreatesApplication;

    public function run(string $enrollmentId): void
    {
        // The parent PHPUnit process holds the suite lock and owns the temporary storage.
        $app = $this->createApplication();
        $session = DB::selectOne('SELECT CONNECTION_ID() AS id, DATABASE() AS db');
        if (! $app->environment('testing') || $session->db !== 'testing') {
            throw new RuntimeException('Unexpected certificate receipt test connection.');
        }

        $app->instance(CertificatePdfService::class, new class extends CertificatePdfService
        {
            public function store(Certificate $certificate): void
            {
                throw new RuntimeException('The second receipt reached PDF generation.');
            }

            public function delete(string $path): void
            {
                throw new RuntimeException('The second receipt attempted to delete a PDF.');
            }
        });

        DB::statement('SET SESSION innodb_lock_wait_timeout = 12');
        echo "connection={$session->id}\n";

        try {
            $enrollment = Enrollment::findOrFail($enrollmentId);
            echo "before={$enrollment->status->value}\n";
            try {
                $app->make(ReceiveCertificateAction::class)($enrollment);
                throw new RuntimeException('The second receipt succeeded.');
            } catch (EnrollmentNotLearningException $exception) {
                echo "conflict={$exception->getStatusCode()}\n";
            }
        } finally {
            DB::rollBack(0);
            DB::disconnect();
        }
    }
}
