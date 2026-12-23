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
use Database\Seeders\Support\SeedCertificate;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ReceiveCertificateCommitTest extends TestCase
{
    use DatabaseMigrations;

    #[DataProvider('commitFailures')]
    public function test_it_compensates_only_a_confirmed_rollback_at_the_real_commit_boundary(string $phase): void
    {
        $disk = Storage::fake('private');
        $enrollment = Enrollment::factory()->learning()->create();
        $exam = MockExam::factory()->for($enrollment->certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);
        $connection = $enrollment->getConnection();
        $this->assertSame(0, $connection->transactionLevel());
        $failure = new RuntimeException('Injected commit boundary failure');
        $attempt = null;
        $observedCommitted = false;

        $this->partialMock(CertificatePdfService::class)->shouldReceive('store')->once()->andReturnUsing(
            function (Certificate $certificate) use ($disk, $connection, $phase, $failure, &$attempt, &$observedCommitted): void {
                $attempt = $certificate;
                $disk->put($certificate->pdf_path, '%PDF-test');

                if ($phase === 'after') {
                    $connection->afterCommit(function () use ($connection, $failure, &$observedCommitted): never {
                        $observedCommitted = ! $connection->getPdo()->inTransaction();

                        throw $failure;
                    });

                    return;
                }

                $this->failNextCommit($connection, $failure, $phase === 'unknown');
            },
        );

        try {
            if ($phase === 'after') {
                $issued = app(ReceiveCertificateAction::class)($enrollment);
                $this->assertSame($attempt, $issued);
                $this->assertTrue($observedCommitted);
                $this->assertSame(0, $connection->transactionLevel());
                $this->assertDatabaseHas('certificates', ['id' => $issued->id, 'pdf_path' => $issued->pdf_path]);
                $this->assertSame(EnrollmentStatus::Passed, $enrollment->refresh()->status);
                $disk->assertExists($issued->pdf_path);

                return;
            }

            try {
                app(ReceiveCertificateAction::class)($enrollment);
                $this->fail('Expected a commit failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception->getPrevious());
            }

            $this->assertInstanceOf(Certificate::class, $attempt);
            $this->assertFalse($connection->getPdo()->inTransaction());
            $this->assertSame(EnrollmentStatus::Learning, $enrollment->refresh()->status);
            $this->assertNull($enrollment->passed_at);
            $this->assertDatabaseMissing('enrollment_status_logs', ['enrollment_id' => $enrollment->id]);
            $this->assertDatabaseCount('certificates', 0);

            if ($phase === 'unknown') {
                $disk->assertExists($attempt->pdf_path);
                $this->assertConnectionReusable($connection);
            } else {
                $disk->assertMissing($attempt->pdf_path);
            }
        } finally {
            if ($phase === 'unknown' && $connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
        }
    }

    public function test_seeding_preserves_the_pdf_and_recovers_the_connection_when_commit_outcome_is_unknown(): void
    {
        $disk = Storage::fake('private');
        $connection = (new Enrollment)->getConnection();
        $this->assertSame(0, $connection->transactionLevel());
        $failure = new RuntimeException('Injected Seeder commit boundary failure');
        $attempt = null;

        $this->partialMock(CertificatePdfService::class)->shouldReceive('store')->once()->andReturnUsing(
            function (Certificate $certificate) use ($disk, $connection, $failure, &$attempt): void {
                $attempt = $certificate;
                $disk->put($certificate->pdf_path, '%PDF-test');
                $this->failNextCommit($connection, $failure, endPdoTransaction: true);
            },
        );

        try {
            try {
                app(SeedCertificate::class)->forNewEnrollment(fn () => Enrollment::factory()->passed()->create());
                $this->fail('Expected a Seeder commit failure.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertInstanceOf(Certificate::class, $attempt);
            $this->assertDatabaseMissing('enrollments', ['id' => $attempt->enrollment_id]);
            $this->assertDatabaseCount('certificates', 0);
            $disk->assertExists($attempt->pdf_path);
            $this->assertConnectionReusable($connection);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
        }
    }

    private function failNextCommit(Connection $connection, RuntimeException $failure, bool $endPdoTransaction): void
    {
        if ($endPdoTransaction) {
            $connection->afterCommit(fn () => $this->fail('A callback from the failed transaction was retained.'));
        }

        $injected = false;
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use ($connection, $failure, $endPdoTransaction, &$injected): void {
            if ($injected || $event->connection !== $connection) {
                return;
            }

            $injected = true;
            if ($endPdoTransaction) {
                // Simulate an ended PDO transaction whose outcome Laravel has not recorded.
                $connection->getPdo()->rollBack();
            }

            throw $failure;
        });
    }

    private function assertConnectionReusable(Connection $connection): void
    {
        $this->assertSame(0, $connection->transactionLevel());
        $pdo = $connection->getPdo();
        $this->assertFalse($pdo->inTransaction());

        $connection->transaction(function () use ($connection, $pdo): void {
            $this->assertSame($pdo, $connection->getPdo());
            $this->assertTrue($pdo->inTransaction());
            $this->assertSame(1, (int) $connection->selectOne('SELECT 1 AS value')->value);
        });

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($pdo->inTransaction());
    }

    public static function commitFailures(): array
    {
        return [
            'before PDO commit' => ['before'],
            'after PDO commit' => ['after'],
            'outcome unavailable' => ['unknown'],
        ];
    }
}
