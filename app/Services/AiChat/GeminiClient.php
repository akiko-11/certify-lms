<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class GeminiClient
{
    public function generate(array $payload): GeminiResult
    {
        $start = hrtime(true);
        $model = (string) config('ai-chat.gemini.model');
        if (preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $model) !== 1) {
            return new GeminiResult(errorCode: 'configuration');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => trim((string) config('ai-chat.gemini.api_key'))])
                ->connectTimeout($this->connectTimeout())
                ->timeout($this->timeout())
                ->withoutRedirecting()
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent', $payload);
        } catch (ConnectionException $exception) {
            $cause = $exception->getPrevious();
            $context = $cause instanceof ConnectException ? $cause->getHandlerContext() : [];

            return new GeminiResult(errorCode: ($context['errno'] ?? null) === 28 ? 'timeout' : 'connection', elapsedMs: $this->elapsed($start));
        } catch (Throwable) {
            return new GeminiResult(errorCode: 'communication', elapsedMs: $this->elapsed($start));
        }

        $elapsed = $this->elapsed($start);
        if (! $response->successful()) {
            return new GeminiResult(errorCode: 'upstream_http', upstreamStatus: $response->status(), elapsedMs: $elapsed);
        }

        $data = $response->json();
        $parts = data_get($data, 'candidates.0.content.parts');
        $finish = data_get($data, 'candidates.0.finishReason');
        $text = '';
        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_string($part['text'] ?? null) && ! ($part['thought'] ?? false)) {
                $text .= $part['text'];
            }
        }

        $version = data_get($data, 'modelVersion');
        $version = is_string($version) && preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $version) === 1 ? $version : $model;
        $valid = preg_match('/\S/u', $text) === 1 && in_array($finish, ['STOP', 'MAX_TOKENS'], true);

        return new GeminiResult(
            content: $valid ? $text : null,
            errorCode: $valid ? null : 'invalid_response',
            model: $version,
            inputTokens: $this->tokenCount(data_get($data, 'usageMetadata.promptTokenCount')),
            outputTokens: $this->tokenCount(data_get($data, 'usageMetadata.candidatesTokenCount')),
            elapsedMs: $elapsed,
        );
    }

    public function timeout(): int
    {
        return max(1, (int) config('ai-chat.gemini.timeout'));
    }

    private function connectTimeout(): int
    {
        return min($this->timeout(), max(1, (int) config('ai-chat.gemini.connect_timeout')));
    }

    private function elapsed(int $start): int
    {
        return (int) ((hrtime(true) - $start) / 1_000_000);
    }

    private function tokenCount(mixed $count): ?int
    {
        return is_int($count) && $count >= 0 && $count <= 4294967295 ? $count : null;
    }
}
