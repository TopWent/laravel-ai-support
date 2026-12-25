<?php

namespace App\Assistant;

final readonly class ModelReply
{
    public function __construct(
        public string $model,
        public string $stopReason,
        public array $content,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
    ) {}

    public function turn(): array
    {
        $content = array_filter(
            $this->content,
            fn (array $block) => $block['type'] !== 'text' || trim($block['text']) !== '',
        );

        return ['role' => 'assistant', 'content' => array_values($content)];
    }

    public function toolUses(): array
    {
        return array_values(array_filter($this->content, fn (array $block) => $block['type'] === 'tool_use'));
    }

    public function costMicroUsd(): int
    {
        $microUsdPerToken = config('assistant.usd_per_million_tokens')[$this->model];

        return (int) round(
            $this->inputTokens * $microUsdPerToken['input']
            + $this->outputTokens * $microUsdPerToken['output']
            + $this->cacheReadTokens * $microUsdPerToken['cache_read']
            + $this->cacheWriteTokens * $microUsdPerToken['cache_write']
        );
    }
}
