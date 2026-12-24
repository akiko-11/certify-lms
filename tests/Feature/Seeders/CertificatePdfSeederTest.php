<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificatePdfException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CertificatePdfService;
use Database\Seeders\CertificateSeeder;
use Database\Seeders\CertificationCategorySeeder;
use Database\Seeders\CertificationSeeder;
use Database\Seeders\EnrollmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CertificatePdfSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_generate_pdfs_for_differently_assigned_qualifications(): void
    {
        $disk = Storage::fake('private');
        [$technicalCoach, $businessCoach] = $this->seedQualifications();
        $demo = User::factory()->student()->inProgress()->count(3)->create();
        User::factory()->student()->graduated()->count(3)->create();

        app(EnrollmentSeeder::class)->setContainer($this->app)(['seededUserIds' => $demo->modelKeys()]);
        $this->seed(CertificateSeeder::class);

        $certificates = Certificate::with('enrollment.statusLogs', 'certification.coaches')->get();
        $this->assertCount(4, $certificates);
        $this->assertCount(1, $certificates->whereIn('user_id', $demo->modelKeys()));
        foreach ($certificates as $certificate) {
            $this->assertSame(EnrollmentStatus::Passed, $certificate->enrollment->status);
            $this->assertTrue($certificate->issued_at->equalTo($certificate->enrollment->passed_at));
            $this->assertTrue($certificate->enrollment->statusLogs->contains('to_status', EnrollmentStatus::Passed));
            $disk->assertExists($certificate->pdf_path);
            $this->assertStringStartsWith('%PDF-', $disk->get($certificate->pdf_path));
        }

        $this->assertTrue($certificates->contains(
            fn (Certificate $certificate): bool => $certificate->certification->coaches->modelKeys() === [$technicalCoach->id],
        ));
        $this->assertTrue($certificates->contains(
            fn (Certificate $certificate): bool => $certificate->certification->coaches->modelKeys() === [$businessCoach->id],
        ));
    }

    public function test_seed_failure_rolls_back_only_the_new_demo_enrollment_and_compensates_its_pdf(): void
    {
        $disk = Storage::fake('private');
        $this->seedQualifications();
        $graduates = User::factory()->student()->graduated()->count(2)->create();
        $existingEnrollment = Enrollment::factory()->passed()->create();
        $connection = $existingEnrollment->getConnection();
        $outerLevel = $connection->transactionLevel();
        $this->assertGreaterThan(0, $outerLevel);
        $existing = Certificate::factory()->forEnrollment($existingEnrollment)->create();
        $disk->put($existing->pdf_path, 'existing');
        $failure = new CertificatePdfException(CertificatePdfException::STORAGE_WRITE);
        $attempts = [];

        $this->partialMock(CertificatePdfService::class)->shouldReceive('store')->twice()->andReturnUsing(
            function (Certificate $certificate) use ($disk, $failure, &$attempts): void {
                $attempts[] = $certificate;
                $disk->put($certificate->pdf_path, 'demo');
                if (count($attempts) === 2) {
                    throw $failure;
                }
            },
        );

        try {
            $this->seed(CertificateSeeder::class);
            $this->fail('Expected the original PDF failure.');
        } catch (CertificatePdfException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($outerLevel, $connection->transactionLevel());
        $this->assertTrue($connection->getPdo()->inTransaction());

        [$saved, $failed] = $attempts;
        $this->assertContains($failed->user_id, $graduates->modelKeys());
        $this->assertModelExists($saved);
        $this->assertModelMissing($failed);
        $this->assertDatabaseMissing('enrollments', ['id' => $failed->enrollment_id]);
        $this->assertDatabaseMissing('enrollment_status_logs', ['enrollment_id' => $failed->enrollment_id]);
        $disk->assertMissing($failed->pdf_path);
        $this->assertSame('demo', $disk->get($saved->pdf_path));
        $this->assertModelExists($existing);
        $this->assertSame('existing', $disk->get($existing->pdf_path));
    }

    private function seedQualifications(): array
    {
        User::factory()->admin()->create();
        $technicalCoach = User::factory()->coach()->create(['email' => 'coach@certify-lms.test']);
        $businessCoach = User::factory()->coach()->create(['email' => 'coach2@certify-lms.test']);
        $this->seed([CertificationCategorySeeder::class, CertificationSeeder::class]);

        return [$technicalCoach, $businessCoach];
    }
}
