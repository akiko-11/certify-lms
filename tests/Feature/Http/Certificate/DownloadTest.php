<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Models\Certificate;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CertificatePdfService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DownloadTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\noriginal certificate";

    private const MISSING = '修了証PDFが見つかりませんでした。';

    public function test_owner_and_staff_download_the_original_attachment(): void
    {
        $disk = Storage::fake('private');
        $certificate = $this->certificate();
        $originalPath = $certificate->pdf_path;
        $disk->put($originalPath, self::PDF);
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $this->assign($certificate, $coach, $admin);
        $this->mock(CertificatePdfService::class)->shouldNotReceive('store');
        $url = route('certificates.download', $certificate);

        $certificate->user->update(['name' => '西之園 春香']);
        $certificate->certification->update(['name' => '基本情報　技術者 試験']);
        $owner = $certificate->user->fresh();
        foreach ([$owner, $coach, $admin] as $actor) {
            $response = $this->actingAs($actor)->get($url);
            $this->assertPdf($response, $certificate);
        }

        $owner->update(['status' => 'graduated']);
        $response = $this->actingAs($owner)->get($url);
        $this->assertPdf($response, $certificate);
        $this->assertSame($originalPath, $certificate->fresh()->pdf_path);
        $this->assertSame(self::PDF, $disk->get($originalPath));
        $this->assertSame('西之園 春香', $owner->fresh()->name);
        $this->assertSame('基本情報　技術者 試験', $certificate->certification->fresh()->name);
    }

    public function test_current_assignment_controls_access_to_a_previously_issued_certificate(): void
    {
        $disk = Storage::fake('private');
        $certificate = $this->certificate();
        $disk->put($certificate->pdf_path, self::PDF);
        $admin = User::factory()->admin()->create();
        $formerCoach = User::factory()->coach()->create();
        $currentCoach = User::factory()->coach()->create();
        $assignment = $this->assign($certificate, $formerCoach, $admin);
        $url = route('certificates.download', $certificate);

        $this->actingAs($currentCoach)->get($url)->assertForbidden();
        $assignment->update(['unassigned_at' => now()]);
        $this->assign($certificate, $currentCoach, $admin);

        $this->actingAs($formerCoach)->get($url)->assertForbidden();
        $this->assertPdf($this->actingAs($currentCoach)->get($url), $certificate);
    }

    public function test_authentication_and_authorization_precede_any_storage_access(): void
    {
        $certificate = $this->certificate();
        $url = route('certificates.download', $certificate);
        Storage::shouldReceive('disk')->with('private')->never();

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->student()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->coach()->create())->get($url)->assertForbidden();
        $certificate->user->update(['status' => 'withdrawn']);
        $certificate->user->delete();
        $this->actingAs($certificate->user)->get($url)->assertForbidden();
    }

    public function test_missing_certificate_and_missing_pdf_have_distinct_404_responses(): void
    {
        Storage::fake('private');
        $certificate = $this->certificate();
        $this->actingAs($certificate->user);
        $this->get(route('certificates.download', 'missing'))->assertNotFound()->assertDontSee(self::MISSING);
        $url = route('certificates.download', $certificate);
        $this->get($url)->assertNotFound()->assertSee(self::MISSING);
        $this->getJson($url)->assertNotFound()->assertExactJson(['message' => self::MISSING]);
        $this->assertModelExists($certificate);
    }

    #[DataProvider('readFailures')]
    public function test_failed_read_distinguishes_a_disappearing_file_from_a_storage_error(bool $stillExists): void
    {
        $certificate = $this->certificate();
        $disk = Mockery::mock(FilesystemAdapter::class);
        Storage::shouldReceive('disk')->with('private')->once()->andReturn($disk);
        $disk->shouldReceive('fileExists')->with($certificate->pdf_path)->twice()->andReturn(true, $stillExists);
        $disk->shouldReceive('get')->with($certificate->pdf_path)->once()->andReturnNull();
        $response = $this->actingAs($certificate->user)->get(route('certificates.download', $certificate));
        if ($stillExists) {
            $response->assertStatus(500)->assertDontSee(self::MISSING)->assertDontSee($certificate->pdf_path);
        } else {
            $response->assertNotFound()->assertSee(self::MISSING);
        }
    }

    public static function readFailures(): array
    {
        return ['disappeared' => [false], 'still exists' => [true]];
    }

    public function test_existing_student_and_staff_screens_link_only_to_available_pdfs(): void
    {
        $disk = Storage::fake('private');
        $certificate = $this->certificate();
        $owner = $certificate->user;
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $this->assign($certificate, $coach, $admin);
        $url = route('certificates.download', $certificate);
        $details = route('enrollments.show', $certificate->enrollment_id);
        $dashboard = route('dashboard.index');
        $qualification = route('admin.certifications.show', $certificate->certification_id);

        $this->actingAs($owner)->get($details)->assertOk()->assertDontSee($url)->assertSee('修了済み');
        $this->get($dashboard)->assertOk()->assertDontSee($url)->assertDontSee('PDF 準備中');

        $disk->put($certificate->pdf_path, self::PDF);
        $this->get($details)->assertOk()->assertSee($url);
        $this->get($dashboard)->assertOk()->assertSee($url);
        $owner->update(['status' => 'graduated']);
        $this->actingAs($owner)->get($dashboard)->assertOk()->assertSee($url);
        foreach ([$coach, $admin] as $actor) {
            $this->actingAs($actor)->get($details)->assertOk()->assertSee($url);
            $this->get($qualification)->assertOk()->assertSee($url);
        }
        $this->actingAs(User::factory()->coach()->create())->get($details)->assertForbidden()->assertDontSee($url);

        $disk->delete($certificate->pdf_path);
        $this->actingAs($owner)->get($dashboard)->assertOk()->assertDontSee($url);
        $this->actingAs($admin)->get($qualification)->assertOk()->assertDontSee($url);
        $this->assertModelExists($certificate);
        $this->assertSame('passed', $certificate->enrollment->status->value);
    }

    public function test_qualification_detail_does_not_query_coach_assignments_per_certificate(): void
    {
        $disk = Storage::fake('private');
        $first = $this->certificate();
        $disk->put($first->pdf_path, self::PDF);
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $this->assign($first, $coach, $admin);
        $this->actingAs($coach);

        $url = route('admin.certifications.show', $first->certification_id);
        $baseline = $this->qualificationQueries($url, [$first]);
        $certificates = [$first];
        for ($i = 0; $i < 4; $i++) {
            $enrollment = Enrollment::factory()->for($first->certification)->passed()->create();
            $certificate = Certificate::factory()->forEnrollment($enrollment)->create();
            $disk->put($certificate->pdf_path, self::PDF);
            $certificates[] = $certificate;
        }

        $this->assertGreaterThan(0, $baseline);
        $this->assertSame($baseline, $this->qualificationQueries($url, $certificates));
    }

    private function qualificationQueries(string $url, array $certificates): int
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $response = $this->get($url)->assertOk();
            foreach ($certificates as $certificate) {
                $response->assertSee(route('certificates.download', $certificate));
            }

            return count(array_filter($connection->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], '`certification_coach_assignments`')
                || str_contains($query['query'], 'from `certifications`')
            ));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    }

    private function certificate(): Certificate
    {
        $owner = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($owner)->passed()->create();

        return Certificate::factory()->forEnrollment($enrollment)->create();
    }

    private function assign(Certificate $certificate, User $coach, User $admin): CertificationCoachAssignment
    {
        return CertificationCoachAssignment::factory()->create([
            'certification_id' => $certificate->certification_id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
        ]);
    }

    private function assertPdf(TestResponse $response, Certificate $certificate): void
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('certificate-'.$certificate->id.'.pdf');
        $this->assertStringNotContainsString('filename*=', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(self::PDF, $response->getContent());
    }
}
