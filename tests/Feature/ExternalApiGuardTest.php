<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AiChat\GeminiClient;
use App\Services\GoogleCalendarService;
use App\Services\StripeCheckoutClient;
use Closure;
use Google\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\Exception\InvalidCountException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Tests\Support\ExternalApiGuard;
use Tests\Support\FaultyJournalStream;
use Tests\Support\GoogleCalendarMockHandler;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

#[Group('external-api')]
class ExternalApiGuardTest extends TestCase
{
    public static function restrictedCurlOptions(?Closure $initialize = null, ?Closure $configure = null): array
    {
        if (! function_exists('curl_init') || ! function_exists('curl_exec')
            || ! defined('CURLOPT_PROTOCOLS') || ! defined('CURLPROTO_FILE')) {
            throw new RuntimeException('A cURL transport with protocol restrictions is required.');
        }

        // Probe configuration on an unused handle before any client can initiate a request.
        $handle = ($initialize ?? curl_init(...))();
        $curl = [CURLOPT_PROTOCOLS => CURLPROTO_FILE, CURLOPT_PROXY => ''];
        if ($handle === false || ! ($configure ?? curl_setopt_array(...))($handle, $curl)) {
            throw new RuntimeException('Could not configure a cURL transport that refuses HTTP(S).');
        }

        return ['curl' => $curl, 'stream' => false];
    }

    public static function isolatedCurlFactory(): Factory
    {
        $factory = new class extends Factory
        {
            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->setHandler(new CurlHandler);
            }
        };
        $factory->globalOptions(self::restrictedCurlOptions());

        return $factory;
    }

    public function test_the_test_application_registers_the_external_api_guard(): void
    {
        $this->assertTrue($this->app->bound(ExternalApiGuard::class));
    }

    #[Group('gemini')]
    public function test_laravel_fakes_work_and_gemini_cannot_hide_an_unmatched_request(): void
    {
        config(['ai-chat.gemini.model' => 'fixture-model', 'ai-chat.gemini.api_key' => 'fixture-key']);
        Http::globalOptions(self::restrictedCurlOptions());
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/fixture-model:generateContent';
        Http::fakeSequence('https://example.invalid/fixture')->push(['value' => 1]);
        $this->assertSame(1, Http::get('https://example.invalid/fixture')->json('value'));

        Http::fake([$url => Http::response(['candidates' => [[
            'finishReason' => 'STOP',
            'content' => ['parts' => [['text' => '回答']]],
        ]]])]);
        $this->assertSame('回答', app(GeminiClient::class)->generate([])->content);

        config(['ai-chat.gemini.model' => 'unmatched-model']);
        $this->assertSame('communication', app(GeminiClient::class)->generate([])->errorCode);
        $this->assertRecorded('gemini: unmatched Laravel HTTP request');
    }

    #[Group('google-calendar')]
    public function test_google_service_uses_the_guard_after_cloning_the_sdk_client(): void
    {
        config(['services.google_calendar' => [
            'client_id' => 'fixture-client',
            'client_secret' => 'fixture-secret',
            'redirect_uri' => 'http://localhost/callback',
        ]]);
        $method = new \ReflectionMethod(GoogleCalendarService::class, 'configuredClient');
        $configured = $method->invoke(app(GoogleCalendarService::class));
        $configured->setHttpClient(new HttpClient(array_replace(
            $configured->getHttpClient()->getConfig(),
            self::restrictedCurlOptions(),
        )));

        try {
            $configured->fetchAccessTokenWithAuthCode('fixture-code');
            $this->fail('Expected the Google transport to reject the request.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Blocked external API request', $exception->getMessage());
        }

        $this->assertRecorded('google-calendar: unmatched Google SDK request');
    }

    #[Group('google-calendar')]
    public function test_google_mock_responses_work_and_queue_exhaustion_is_recorded(): void
    {
        $client = new HttpClient([
            'handler' => HandlerStack::create(new GoogleCalendarMockHandler([new Response(200)])),
        ]);
        $url = 'https://example.invalid/fixture';

        $this->assertSame(200, $client->get($url)->getStatusCode());
        try {
            $client->get($url);
            $this->fail('Expected the mock to reject an extra request.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Blocked external API request', $exception->getMessage());
        }

        $this->assertRecorded('google-calendar: exhausted Google SDK mock queue');
    }

    #[Group('stripe')]
    public function test_stripe_blocks_create_and_retrieve_and_restores_the_previous_transport(): void
    {
        config(['stripe.mode' => 'test', 'stripe.secret_key' => 'sk_test_fixture']);
        $checkout = app(StripeCheckoutClient::class);
        $transport = (new \ReflectionProperty($checkout, 'transport'))->getValue($checkout);
        (new \ReflectionProperty(CurlClient::class, 'defaultOptions'))->setValue($transport, self::restrictedCurlOptions()['curl']);
        $this->assertNotSame(CurlClient::class, $transport::class);
        $previous = ApiRequestor::httpClient();

        foreach ([
            fn () => $checkout->create([], 'fixture'),
            fn () => $checkout->retrieve('cs_test_fixture'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected the Stripe transport to reject the request.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Blocked external API request', $exception->getMessage());
            }
            $this->assertSame($previous, ApiRequestor::httpClient());
        }

        $this->assertRecorded("stripe: Checkout create\nstripe: Checkout retrieve");
    }

    #[Group('gemini')]
    public function test_child_process_attempts_are_detected_even_after_a_normal_exit(): void
    {
        $worker = $this->geminiWorker();
        $worker->mustRun();

        $this->assertSame("worker completed\n", $worker->getOutput());
        $this->assertSame('testing', DB::selectOne('select database() as db')->db);
        $this->assertRecorded('gemini: unmatched Laravel HTTP request');
    }

    public function test_rejects_even_when_recording_fails_and_reports_the_failure_once(): void
    {
        $path = storage_path('unwritable-attempts.log');
        $this->assertTrue(symlink('/dev/full', $path));
        $guard = new ExternalApiGuard($path);

        try {
            $guard->reject('gemini', 'fixture request');
        } catch (RuntimeException) {
            // Simulate the application converting the rejection into an ordinary failure response.
        } finally {
            unlink($path);
        }

        try {
            $guard->assertNoAttempts();
            $this->fail('Expected the recording failure to be detected.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('Could not record', $exception->getMessage());
        }

        $guard->assertNoAttempts();
    }

    #[TestWith(['lock'])]
    #[TestWith(['partial'])]
    #[TestWith(['read'])]
    #[TestWith(['truncate'])]
    public function test_journal_faults_fail_closed_and_recovery_drains_the_record(string $fault): void
    {
        $this->assertTrue(stream_wrapper_register(FaultyJournalStream::SCHEME, FaultyJournalStream::class));
        FaultyJournalStream::$contents = '';
        $guard = new ExternalApiGuard(FaultyJournalStream::SCHEME.'://log');
        $writeFault = in_array($fault, ['lock', 'partial'], true);

        try {
            FaultyJournalStream::$fault = $writeFault ? $fault : null;
            try {
                $guard->reject('gemini', 'fixture request');
            } catch (RuntimeException $failure) {
                $this->assertStringStartsWith($writeFault ? 'Could not record' : 'Blocked external API request', $failure->getMessage());
            }

            if (! $writeFault) {
                FaultyJournalStream::$fault = $fault;
                try {
                    $guard->assertNoAttempts();
                    $this->fail('A failed journal inspection must fail the test.');
                } catch (RuntimeException $failure) {
                    $this->assertSame(
                        $fault === 'read'
                            ? 'Could not read the external API journal.'
                            : "Could not clear the external API journal.\ngemini: fixture request",
                        $failure->getMessage(),
                    );
                }
                $this->assertSame("gemini: fixture request\n", FaultyJournalStream::$contents);
            }

            FaultyJournalStream::$fault = null;
            try {
                $guard->assertNoAttempts();
                $this->fail('Recovery must report the failure or existing record.');
            } catch (AssertionFailedError $failure) {
                $this->assertStringContainsString($writeFault ? 'Could not record' : 'gemini: fixture request', $failure->getMessage());
            }

            $guard->assertNoAttempts();
            $this->assertSame('', FaultyJournalStream::$contents);
        } finally {
            FaultyJournalStream::$fault = null;
            FaultyJournalStream::$contents = '';
            stream_wrapper_unregister(FaultyJournalStream::SCHEME);
        }
    }

    #[Group('gemini')]
    public function test_child_process_cannot_hide_a_recording_failure(): void
    {
        $path = TestEnvironment::externalApiJournal();
        if (is_file($path)) {
            app(ExternalApiGuard::class)->assertNoAttempts();
            $this->assertTrue(unlink($path));
        }
        $this->assertTrue(symlink('/dev/full', $path));
        $worker = $this->geminiWorker();

        try {
            $worker->mustRun();
            $this->fail('The parent must reject a worker with a recording failure.');
        } catch (ProcessFailedException $failure) {
            $this->assertSame($worker, $failure->getProcess());
            $this->assertSame(75, $worker->getExitCode());
            $this->assertSame("worker completed\n", $worker->getOutput());
            $this->assertSame("Could not record an unexpected external API request.\n", $worker->getErrorOutput());
        } finally {
            unlink($path);
        }

        app(ExternalApiGuard::class)->assertNoAttempts();
    }

    #[Group('gemini')]
    public function test_gemini_is_blocked_independently_without_the_guard(): void
    {
        config(['ai-chat.gemini.model' => 'fixture-model', 'ai-chat.gemini.api_key' => 'fixture-key']);
        $guarded = Http::getFacadeRoot();
        $error = null;
        try {
            $isolated = self::isolatedCurlFactory();
            $isolated->globalOptions(self::restrictedCurlOptions() + [
                'on_stats' => function (TransferStats $stats) use (&$error): void {
                    $error = $stats->getHandlerErrorData();
                },
            ]);
            Http::swap($isolated);

            $this->assertSame('communication', app(GeminiClient::class)->generate([])->errorCode);
            $this->assertSame(CURLE_UNSUPPORTED_PROTOCOL, $error);
            app(ExternalApiGuard::class)->assertNoAttempts();
        } finally {
            Http::swap($guarded);
        }
    }

    #[Group('google-calendar')]
    public function test_google_token_exchange_is_blocked_independently_without_the_guard(): void
    {
        $client = new Client;
        $client->setClientId('fixture-client');
        $client->setClientSecret('fixture-secret');
        $client->setRedirectUri('http://localhost/callback');
        $client->setHttpClient(new HttpClient(self::restrictedCurlOptions() + [
            'handler' => HandlerStack::create(new CurlHandler),
        ]));

        try {
            $client->fetchAccessTokenWithAuthCode('fixture-code');
            $this->fail('The isolated transport should reject HTTPS.');
        } catch (RequestException $failure) {
            $this->assertSame(CURLE_UNSUPPORTED_PROTOCOL, $failure->getHandlerContext()['errno']);
        }

        app(ExternalApiGuard::class)->assertNoAttempts();
    }

    #[Group('gemini')]
    public function test_child_process_has_independent_network_protection_without_the_guard(): void
    {
        $worker = $this->geminiWorker(withoutGuard: true);
        $worker->mustRun();

        $this->assertSame("independent transport blocked HTTPS\nworker completed\n", $worker->getOutput());
        app(ExternalApiGuard::class)->assertNoAttempts();
    }

    public function test_teardown_preserves_both_mockery_and_guard_failures(): void
    {
        $guard = app(ExternalApiGuard::class);
        $original = new InvalidCountException('fixture Mockery expectation failed');

        try {
            $guard->reject('gemini', 'fixture request');
        } catch (RuntimeException) {
            // Simulate application error handling.
        }

        try {
            self::tearDownWithExternalApiCheck(static fn () => throw $original, $guard);
            $this->fail('Both failures should be reported.');
        } catch (RuntimeException $failure) {
            $this->assertSame($original, $failure->getPrevious());
            $this->assertStringContainsString('fixture Mockery expectation failed', $failure->getMessage());
            $this->assertStringContainsString('Unexpected external API requests:', $failure->getMessage());
            $this->assertStringContainsString('gemini: fixture request', $failure->getMessage());
        }

        $guard->assertNoAttempts();

        try {
            self::tearDownWithExternalApiCheck(static fn () => throw $original, $guard);
            $this->fail('The original cleanup failure should propagate.');
        } catch (InvalidCountException $failure) {
            $this->assertSame($original, $failure);
        }
    }

    public function test_teardown_io_faults_do_not_contaminate_later_phpunit_cases(): void
    {
        $report = storage_path('journal-lifecycle.xml');
        $fixture = base_path('tests/Support/Fixtures/ExternalApiJournalLifecycle.php');
        $worker = new Process([
            PHP_BINARY, base_path('vendor/bin/phpunit'), '--no-configuration', '--bootstrap', base_path('vendor/autoload.php'),
            '--colors=never', '--order-by=default', '--log-junit', $report, $fixture,
        ], base_path());

        $this->assertSame(2, $worker->run(), $worker->getOutput().$worker->getErrorOutput());
        $xml = simplexml_load_file($report);
        $this->assertNotFalse($xml);
        $cases = [];
        foreach ($xml->xpath('//testcase') as $case) {
            $cases[(string) $case['name']] = [
                isset($case->skipped) ? 'skipped' : (isset($case->error) ? 'error' : (isset($case->failure) ? 'failure' : 'pass')),
                (string) ($case->error ?? $case->failure ?? ''),
            ];
        }
        $this->assertSame([
            'test_read_failure' => 'error',
            'test_no_violation_after_read_failure' => 'pass',
            'test_truncate_failure' => 'error',
            'test_no_violation_after_truncate_failure' => 'pass',
            'test_a_new_violation_is_detected' => 'failure',
        ], array_map(fn (array $result): string => $result[0], $cases));
        $this->assertStringContainsString('Could not read the external API journal.', $cases['test_read_failure'][1]);
        $this->assertStringContainsString('Could not clear the external API journal.', $cases['test_truncate_failure'][1]);
        $this->assertStringContainsString('gemini: fixture truncate', $cases['test_truncate_failure'][1]);
        $this->assertStringContainsString('gemini: fixture new', $cases['test_a_new_violation_is_detected'][1]);
    }

    #[Group('gemini')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_unsafe_curl_preflight_stops_before_creating_a_request(bool $initializes): void
    {
        $configured = false;
        try {
            self::restrictedCurlOptions(
                fn () => $initializes ? curl_init() : false,
                function () use (&$configured): bool {
                    $configured = true;

                    return false;
                },
            );
            $this->fail('An unsafe configuration must be rejected before any request.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Could not configure a cURL transport that refuses HTTP(S).', $failure->getMessage());
        }
        $this->assertSame($initializes, $configured);
    }

    private function geminiWorker(bool $withoutGuard = false): Process
    {
        return new Process([PHP_BINARY, '-r', <<<'WORKER'
            require 'vendor/autoload.php';
            $app = (new class { use Tests\CreatesApplication; })->createApplication();
            $app['config']->set('ai-chat.gemini.model', 'worker-fixture');
            $app['config']->set('ai-chat.gemini.api_key', 'fixture-key');
            if (Illuminate\Support\Facades\DB::selectOne('select database() as db')->db !== 'testing') {
                exit(1);
            }
            $withoutGuard = $argv[1] === 'without-guard';
            $factory = $withoutGuard ? Tests\Feature\ExternalApiGuardTest::isolatedCurlFactory() : Illuminate\Support\Facades\Http::getFacadeRoot();
            $transportError = null;
            $factory->globalOptions(Tests\Feature\ExternalApiGuardTest::restrictedCurlOptions() + [
                'on_stats' => function (GuzzleHttp\TransferStats $stats) use (&$transportError): void {
                    $transportError = $stats->getHandlerErrorData();
                },
            ]);
            if ($withoutGuard) {
                Illuminate\Support\Facades\Http::swap($factory);
            }
            if ($app->make(App\Services\AiChat\GeminiClient::class)->generate([])->errorCode !== 'communication') {
                exit(2);
            }
            if ($withoutGuard) {
                if ($transportError !== CURLE_UNSUPPORTED_PROTOCOL) {
                    exit(3);
                }
                echo "independent transport blocked HTTPS\n";
            }
            echo "worker completed\n";
            WORKER, $withoutGuard ? 'without-guard' : 'guarded'], base_path());
    }

    private function assertRecorded(string $expected): void
    {
        $guard = app(ExternalApiGuard::class);

        try {
            $guard->assertNoAttempts();
            $this->fail('Expected an external API attempt to be recorded.');
        } catch (AssertionFailedError $exception) {
            $this->assertSame("Unexpected external API requests:\n".$expected, $exception->getMessage());
        }

        $guard->assertNoAttempts();
    }
}
