<?php

declare(strict_types=1);

namespace Tests\Support\Fixtures;

use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\ExternalApiGuard;
use Tests\Support\FaultyJournalStream;
use Tests\TestCase;

// Invoked explicitly by ExternalApiGuardTest. Its intentional failures stay outside the main suite.
final class ExternalApiJournalLifecycle extends TestCase
{
    public function test_read_failure(): void
    {
        $this->injectFault('read');
    }

    public function test_no_violation_after_read_failure(): void
    {
        FaultyJournalStream::$fault = null;
        $this->assertNotEmpty(FaultyJournalStream::$contents);
    }

    public function test_truncate_failure(): void
    {
        $this->injectFault('truncate');
    }

    public function test_no_violation_after_truncate_failure(): void
    {
        FaultyJournalStream::$fault = null;
        $this->assertNotEmpty(FaultyJournalStream::$contents);
    }

    public function test_a_new_violation_is_detected(): void
    {
        $worker = new Process([PHP_BINARY, '-r', <<<'WORKER'
            require 'vendor/autoload.php';
            $app = (new class { use Tests\CreatesApplication; })->createApplication();
            try {
                $app->make(Tests\Support\ExternalApiGuard::class)->reject('gemini', 'fixture new');
            } catch (RuntimeException $failure) {
                if (! str_starts_with($failure->getMessage(), 'Blocked external API request')) {
                    throw $failure;
                }
            }
            WORKER], base_path());
        $worker->mustRun();
    }

    protected function setUp(): void
    {
        if (in_array($this->name(), ['test_read_failure', 'test_truncate_failure'], true)) {
            if (! in_array(FaultyJournalStream::SCHEME, stream_get_wrappers(), true)) {
                stream_wrapper_register(FaultyJournalStream::SCHEME, FaultyJournalStream::class);
            }
            FaultyJournalStream::$contents = '';
            putenv('CERTIFY_TEST_EXTERNAL_API_JOURNAL='.FaultyJournalStream::SCHEME.'://log');
        }

        parent::setUp();
    }

    private function injectFault(string $fault): void
    {
        $this->record($fault);
        FaultyJournalStream::$fault = $fault;
    }

    private function record(string $label): void
    {
        try {
            app(ExternalApiGuard::class)->reject('gemini', 'fixture '.$label);
        } catch (RuntimeException $failure) {
            $this->assertStringStartsWith('Blocked external API request', $failure->getMessage());
        }
    }
}
