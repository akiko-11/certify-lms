<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AiChat;

use App\Services\AiChat\GeminiClient;
use App\Services\AiChat\GeminiResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

#[Group('external-api')]
#[Group('gemini')]
final class GeminiClientTest extends TestCase
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/fixture-model:generateContent';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai-chat.gemini.model' => 'fixture-model',
            'ai-chat.gemini.api_key' => 'fixture-key',
        ]);
    }

    public function test_success_maps_content_and_usage_and_sends_the_prompt_as_json(): void
    {
        $prompt = [
            'systemInstruction' => ['parts' => [['text' => '相談に答えてください']]],
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => '前の質問']]],
                ['role' => 'model', 'parts' => [['text' => '前の回答']]],
                ['role' => 'user', 'parts' => [['text' => '今回の質問']]],
            ],
        ];
        Http::fake([self::URL => Http::response([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => '回答']]],
            ]],
            'modelVersion' => 'fixture-model-v2',
            'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 5],
        ])]);

        $result = app(GeminiClient::class)->generate($prompt);

        $this->assertInstanceOf(GeminiResult::class, $result);
        $this->assertSame('回答', $result->content);
        $this->assertSame('fixture-model-v2', $result->model);
        $this->assertSame(12, $result->inputTokens);
        $this->assertSame(5, $result->outputTokens);
        $this->assertNull($result->errorCode);
        $this->assertNull($result->upstreamStatus);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::URL
            && $request->hasHeader('x-goog-api-key', 'fixture-key')
            && $request->hasHeader('Content-Type', 'application/json')
            && json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) === $prompt);
    }

    public function test_connection_exception_is_reported_after_one_attempt(): void
    {
        $attempts = 0;
        Http::fake([self::URL => function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('Fixture connection failure.');
        }]);

        $result = app(GeminiClient::class)->generate([]);

        $this->assertSame('connection', $result->errorCode);
        $this->assertNull($result->content);
        $this->assertNull($result->upstreamStatus);
        $this->assertSame(1, $attempts);
    }

    #[TestWith([429])]
    #[TestWith([503])]
    #[TestWith([400])]
    public function test_http_error_keeps_the_upstream_status_after_one_attempt(int $status): void
    {
        Http::fake([self::URL => Http::response([], $status)]);

        $result = app(GeminiClient::class)->generate([]);

        $this->assertSame('upstream_http', $result->errorCode);
        $this->assertSame($status, $result->upstreamStatus);
        $this->assertNull($result->content);
        Http::assertSentCount(1);
    }

    #[TestWith([[]])]
    #[TestWith([[['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '']]]]]])]
    #[TestWith([[['finishReason' => 'STOP', 'content' => ['parts' => [['text' => " \t\n"]]]]]])]
    public function test_empty_responses_are_rejected_after_one_attempt(array $candidates): void
    {
        Http::fake([self::URL => Http::response(['candidates' => $candidates])]);

        $result = app(GeminiClient::class)->generate([]);

        $this->assertSame('invalid_response', $result->errorCode);
        $this->assertNull($result->content);
        $this->assertNull($result->upstreamStatus);
        Http::assertSentCount(1);
    }
}
