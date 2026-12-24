<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAiChatAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        self::ensureAvailable();

        return $next($request);
    }

    public static function ensureAvailable(): void
    {
        abort_unless(config('ai-chat.enabled', true), 404);
        abort_if(trim((string) config('ai-chat.gemini.api_key')) === '', 500, 'AI相談を現在利用できません。');
    }
}
