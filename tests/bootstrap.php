<?php

declare(strict_types=1);

use Tests\CreatesApplication;
use Tests\Support\TestEnvironment;

require_once dirname(__DIR__).'/vendor/autoload.php';

TestEnvironment::start();

(new class
{
    use CreatesApplication;
})->createApplication(lockDatabase: true);
