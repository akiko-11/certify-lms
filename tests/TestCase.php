<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use Tests\Support\ExternalApiGuard;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function tearDown(): void
    {
        $guard = $this->app?->bound(ExternalApiGuard::class)
            ? $this->app->make(ExternalApiGuard::class)
            : null;

        self::tearDownWithExternalApiCheck(fn () => parent::tearDown(), $guard);
    }

    protected static function tearDownWithExternalApiCheck(Closure $tearDown, ?ExternalApiGuard $guard): void
    {
        $tearDownFailure = null;
        try {
            $tearDown();
        } catch (Throwable $failure) {
            $tearDownFailure = $failure;
        }

        try {
            $guard?->assertNoAttempts(retireOnIoFailure: true);
        } catch (Throwable $guardFailure) {
            if ($tearDownFailure === null) {
                throw $guardFailure;
            }

            $message = $tearDownFailure::class.': '.$tearDownFailure->getMessage()
                .PHP_EOL.$guardFailure::class.': '.$guardFailure->getMessage();
            throw $tearDownFailure instanceof AssertionFailedError
                ? new AssertionFailedError($message, 0, $tearDownFailure)
                : new RuntimeException($message, 0, $tearDownFailure);
        }

        if ($tearDownFailure !== null) {
            throw $tearDownFailure;
        }
    }
}
