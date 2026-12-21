<?php

declare(strict_types=1);

namespace App\Services\AiChat;

final class GeminiResult
{
    public function __construct(
        public readonly ?string $content = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $model = null,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $elapsedMs = null,
        public readonly ?int $upstreamStatus = null,
    ) {}

    public function metadata(): array
    {
        return [
            'model' => $this->model,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'response_time_ms' => $this->elapsedMs,
            'error_code' => $this->errorCode,
            'upstream_status' => $this->upstreamStatus,
        ];
    }
}
