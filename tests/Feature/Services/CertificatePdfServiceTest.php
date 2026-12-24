<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\Certification\CertificatePdfException;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\User;
use App\Services\CertificatePdfService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CertificatePdfServiceTest extends TestCase
{
    private const PATH = 'certificates/example.pdf';

    public function test_it_renders_the_provided_template_to_a_pdf_on_the_private_disk(): void
    {
        $disk = Storage::fake('private');
        $public = Storage::fake('public');

        app(CertificatePdfService::class)->store($this->certificate());

        $disk->assertExists(self::PATH);
        $public->assertMissing(self::PATH);
        $contents = $disk->get(self::PATH);
        $this->assertNotEmpty($contents);
        $this->assertStringStartsWith('%PDF-', $contents);
    }

    public function test_delete_removes_only_the_requested_file_and_accepts_an_already_missing_file(): void
    {
        $disk = Storage::fake('private');
        $disk->put(self::PATH, 'target');
        $disk->put('certificates/other.pdf', 'other');
        $service = app(CertificatePdfService::class);

        $service->delete(self::PATH);
        $service->delete(self::PATH);

        $disk->assertMissing(self::PATH);
        $this->assertSame('other', $disk->get('certificates/other.pdf'));
    }

    public function test_an_existing_pdf_is_preserved_and_cannot_be_compensated(): void
    {
        $disk = Storage::fake('private');
        $disk->put(self::PATH, 'original');
        View::shouldReceive('make')->never();

        $exception = $this->captureFailure(fn () => app(CertificatePdfService::class)->store($this->certificate()));

        $this->assertSame('collision', $exception->operation);
        $this->assertFalse($exception->mayHaveWrittenFile());
        $this->assertSame('original', $disk->get(self::PATH));
    }

    public function test_generation_failure_is_reported_without_starting_a_write(): void
    {
        $disk = Storage::fake('private');
        $cause = new RuntimeException('Internal renderer detail');
        View::shouldReceive('make')->once()->andThrow($cause);

        $exception = $this->captureFailure(fn () => app(CertificatePdfService::class)->store($this->certificate()));

        $this->assertSame('generation', $exception->operation);
        $this->assertFalse($exception->mayHaveWrittenFile());
        $this->assertSame($cause, $exception->getPrevious());
        $this->assertStringNotContainsString($cause->getMessage(), $exception->getMessage());
        $disk->assertMissing(self::PATH);
    }

    public function test_storage_check_failure_cannot_be_compensated(): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        Storage::shouldReceive('disk')->with('private')->once()->andReturn($disk);
        $cause = new RuntimeException('Internal storage detail');
        $disk->shouldReceive('exists')->with(self::PATH)->once()->andThrow($cause);
        $disk->shouldReceive('put')->never();

        $exception = $this->captureFailure(fn () => app(CertificatePdfService::class)->store($this->certificate()));

        $this->assertSame('storage_check', $exception->operation);
        $this->assertFalse($exception->mayHaveWrittenFile());
        $this->assertSame($cause, $exception->getPrevious());
    }

    /** @dataProvider storageFailures */
    public function test_write_failure_is_reported_as_potentially_leaving_a_file(bool $throws): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        Storage::shouldReceive('disk')->with('private')->once()->andReturn($disk);
        $disk->shouldReceive('exists')->with(self::PATH)->once()->andReturnFalse();
        $cause = $throws ? new RuntimeException('Internal write detail') : null;
        $write = $disk->shouldReceive('put')->with(self::PATH, '%PDF-stub')->once();
        if ($cause !== null) {
            $write->andThrow($cause);
        } else {
            $write->andReturnFalse();
        }
        $disk->shouldReceive('delete')->never();
        $service = Mockery::mock(CertificatePdfService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('generatePdf')->once()->andReturn('%PDF-stub');

        $exception = $this->captureFailure(fn () => $service->store($this->certificate()));

        $this->assertSame('storage_write', $exception->operation);
        $this->assertTrue($exception->mayHaveWrittenFile());
        $this->assertSame($cause, $exception->getPrevious());
    }

    /** @dataProvider storageFailures */
    public function test_delete_failure_is_reported(bool $throws): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        Storage::shouldReceive('disk')->with('private')->once()->andReturn($disk);
        $disk->shouldReceive('fileExists')->with(self::PATH)->once()->andReturnTrue();
        $cause = $throws ? new RuntimeException('Internal delete detail') : null;
        $delete = $disk->shouldReceive('delete')->with(self::PATH)->once();
        if ($cause !== null) {
            $delete->andThrow($cause);
        } else {
            $delete->andReturnFalse();
        }

        $exception = $this->captureFailure(fn () => app(CertificatePdfService::class)->delete(self::PATH));

        $this->assertSame('deletion', $exception->operation);
        $this->assertFalse($exception->mayHaveWrittenFile());
        $this->assertSame($cause, $exception->getPrevious());
    }

    public static function storageFailures(): array
    {
        return [
            'returns false' => [false],
            'throws' => [true],
        ];
    }

    private function certificate(): Certificate
    {
        return (new Certificate(['pdf_path' => self::PATH, 'issued_at' => now()]))
            ->setRelation('user', new User(['name' => '山田 花子']))
            ->setRelation('certification', new Certification(['name' => '基本情報技術者試験']));
    }

    private function captureFailure(callable $operation): CertificatePdfException
    {
        try {
            $operation();
        } catch (CertificatePdfException $exception) {
            return $exception;
        }

        $this->fail('Expected a certificate PDF exception.');
    }
}
