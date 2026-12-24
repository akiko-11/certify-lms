<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

final class GoogleCalendarMockHandler extends MockHandler
{
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        if (count($this) === 0) {
            app(ExternalApiGuard::class)->reject('google-calendar', 'exhausted Google SDK mock queue');
        }

        return parent::__invoke($request, $options);
    }
}
