<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use OutOfBoundsException;
use PHPUnit\Framework\AssertionFailedError;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Stripe\HttpClient\CurlClient;
use Throwable;

final class ExternalApiGuard
{
    private const RECORDING_FAILURE = 'Could not record an unexpected external API request.';

    private bool $recordingFailed = false;

    public function __construct(
        private readonly string $journal,
        private readonly bool $worker = false,
    ) {}

    public static function install(Application $app): void
    {
        // The bootstrap gives the parent and its PHP workers the same temporary storage.
        $guard = new self(TestEnvironment::externalApiJournal(), worker: ! TestEnvironment::ownsStorage());
        $app->instance(self::class, $guard);

        Http::swap(new class($app->make(Dispatcher::class), $guard) extends Factory
        {
            public function __construct(Dispatcher $dispatcher, private readonly ExternalApiGuard $guard)
            {
                parent::__construct($dispatcher);
            }

            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->setHandler(
                    fn () => $this->guard->reject('gemini', 'unmatched Laravel HTTP request'),
                );
            }
        });
        Http::preventStrayRequests();
        Http::globalMiddleware(static function (callable $next) use ($guard): Closure {
            return static function (RequestInterface $request, array $options) use ($next, $guard) {
                try {
                    return $next($request, $options);
                } catch (RuntimeException $exception) {
                    // Laravel 10 rejects unmatched requests synchronously in its stub handler.
                    if (str_starts_with($exception->getMessage(), 'Attempted request to [')
                        && str_ends_with($exception->getMessage(), '] without a matching fake.')) {
                        $guard->reject('gemini', 'unmatched Laravel HTTP request');
                    }

                    if ($exception instanceof OutOfBoundsException
                        && $exception->getMessage() === 'A request was made, but the response sequence is empty.') {
                        $guard->reject('gemini', 'exhausted Laravel HTTP response sequence');
                    }

                    throw $exception;
                }
            };
        });

        $app->bind(GoogleClient::class, static function () use ($guard): GoogleClient {
            $client = new GoogleClient;
            $client->setHttpClient(new HttpClient([
                'handler' => HandlerStack::create(static fn () => $guard->reject('google-calendar', 'unmatched Google SDK request')),
            ]));

            return $client;
        });

        $app->bind(CurlClient::class, static fn () => new class($guard) extends CurlClient
        {
            public function __construct(private readonly ExternalApiGuard $guard)
            {
                parent::__construct();
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $operation = match ($method) {
                    'post' => 'Checkout create',
                    'get' => 'Checkout retrieve',
                    default => 'unmatched Stripe SDK request',
                };

                $this->guard->reject('stripe', $operation);
            }
        });
    }

    public function reject(string $api, string $operation): never
    {
        $message = "$api: $operation";
        try {
            $this->withJournal(static function ($file) use ($message): void {
                $line = $message.PHP_EOL;
                if (@fseek($file, 0, SEEK_END) !== 0 || @fwrite($file, $line) !== strlen($line) || ! @fflush($file)) {
                    throw new RuntimeException(self::RECORDING_FAILURE);
                }
            });
        } catch (Throwable $failure) {
            if (! $this->recordingFailed && $this->worker) {
                // Worker callers already check the exit status even if the application caught the rejection.
                register_shutdown_function(static function (): void {
                    fwrite(STDERR, self::RECORDING_FAILURE.PHP_EOL);
                    exit(75);
                });
            }
            $this->recordingFailed = true;

            throw new RuntimeException(self::RECORDING_FAILURE, 0, $failure);
        }

        throw new RuntimeException("Blocked external API request [$message].");
    }

    public function assertNoAttempts(bool $retireOnIoFailure = false): void
    {
        try {
            $attempts = $this->withJournal(static function ($file): string {
                $attempts = @stream_get_contents($file);
                if ($attempts === false || feof($file) === false) {
                    throw new RuntimeException('Could not read the external API journal.');
                }
                if (! @ftruncate($file, 0)) {
                    throw new RuntimeException(trim('Could not clear the external API journal.'.PHP_EOL.$attempts));
                }

                return trim($attempts);
            });
        } catch (RuntimeException $failure) {
            $message = $failure->getMessage();
            if ($this->recordingFailed) {
                $message .= PHP_EOL.self::RECORDING_FAILURE;
            }
            if ($retireOnIoFailure) {
                try {
                    TestEnvironment::retireExternalApiJournal($this->journal);
                } catch (Throwable $replacementFailure) {
                    $message .= PHP_EOL.$replacementFailure->getMessage();
                }
            }

            throw new RuntimeException($message, 0, $failure);
        }

        if ($this->recordingFailed) {
            $this->recordingFailed = false;
            $attempts = trim($attempts.PHP_EOL.self::RECORDING_FAILURE);
        }

        if ($attempts !== '') {
            throw new AssertionFailedError("Unexpected external API requests:\n".$attempts);
        }
    }

    private function withJournal(Closure $operation): mixed
    {
        $file = @fopen($this->journal, 'c+');
        if ($file === false) {
            throw new RuntimeException('Could not open the external API journal.');
        }

        try {
            if (! @flock($file, LOCK_EX)) {
                throw new RuntimeException('Could not lock the external API journal.');
            }

            $result = $operation($file);
        } catch (Throwable $failure) {
            @fclose($file);

            throw $failure;
        }

        if (! @fclose($file)) {
            throw new RuntimeException('Could not close the external API journal.');
        }

        return $result;
    }
}
