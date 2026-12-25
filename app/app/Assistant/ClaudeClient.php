<?php

namespace App\Assistant;

use Anthropic\Client;

class ClaudeClient implements ModelClient
{
    public function __construct(private Client $client, private string $model, private string $effort) {}

    public function send(string $instructions, array $tools, array $turns): ModelReply
    {
        $message = $this->client->messages->create(
            model: $this->model,
            maxTokens: 3000,
            system: $instructions,
            tools: $tools,
            messages: $turns,
            outputConfig: ['effort' => $this->effort],
            cacheControl: ['type' => 'ephemeral'],
        );

        return new ModelReply(
            model: $this->model,
            stopReason: (string) $message->stopReason,
            content: json_decode(json_encode($message->content, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
            inputTokens: $message->usage->inputTokens,
            outputTokens: $message->usage->outputTokens,
            cacheReadTokens: $message->usage->cacheReadInputTokens ?? 0,
            cacheWriteTokens: $message->usage->cacheCreationInputTokens ?? 0,
        );
    }
}
