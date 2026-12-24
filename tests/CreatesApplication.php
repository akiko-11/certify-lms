<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Support\ExternalApiGuard;
use Tests\Support\TestEnvironment;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(bool $lockDatabase = false): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        TestEnvironment::configure($app, $lockDatabase);

        $app->make(Kernel::class)->bootstrap();

        ExternalApiGuard::install($app);

        return $app;
    }
}
