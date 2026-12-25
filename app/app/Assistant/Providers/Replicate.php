<?php

namespace App\Assistant\Providers;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Gateway\Concerns\HandlesFailoverErrors;
use Laravel\Ai\Gateway\OpenAiCompatible\Concerns\MapsChatCompletionTools;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;

/** GPT-5.6 Luna takes no tools on Replicate, so tool calls are written as JSON in the messages. */
class Replicate extends TextOnlyProvider
{
    use HandlesFailoverErrors;
    use MapsChatCompletionTools;

    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $timeout = min($timeout ?? 60, 60);

        $response = $this->withErrorHandling($this->name(), fn () => Http::withToken($this->config['key'])
            ->withHeaders(['Prefer' => "wait={$timeout}", 'Cancel-After' => "{$timeout}s"])
            ->timeout($timeout + 5)
            ->post("https://api.replicate.com/v1/models/{$model}/predictions", ['input' => [
                'messages' => [
                    ['role' => 'system', 'content' => $instructions."\n".$this->protocol($tools)],
                    ...array_merge(...array_map($this->toChat(...), $messages)),
                ],
                'max_completion_tokens' => $options?->maxTokens,
                ...($options?->providerOptions($this->driver()) ?? []),
            ]])
            ->throw());

        $status = $response->json('status');
        if ($status !== 'succeeded') {
            $error = "Replicate did not finish ({$status}). {$response->json('error')}";

            throw $status === 'failed' ? new AiException($error) : new ProviderOverloadedException($error);
        }

        $text = implode('', (array) $response->json('output'));
        $reply = json_decode(Str::match('/\{.*\}/s', $text), true);
        $tool = $reply['tool'] ?? null;
        $answer = $reply['answer'] ?? null;

        return (new StepResponse(
            text: is_string($answer) ? $answer : '',
            toolCalls: is_string($tool) ? [new ToolCall(Str::random(9), $tool, (array) ($reply['input'] ?? []))] : [],
            finishReason: match (true) {
                is_string($tool) => FinishReason::ToolCalls,
                is_string($answer) => FinishReason::Stop,
                default => FinishReason::Unknown,
            },
            usage: new TextUsage(
                (int) $response->json('metrics.token_input_count'),
                (int) $response->json('metrics.token_output_count'),
            ),
            meta: new Meta($this->name(), $model),
        ))->withRawResponse($response);
    }

    private function protocol(array $tools): string
    {
        return implode("\n", [
            'Your tools: '.$this->json($this->mapTools($tools, $this)),
            'Every message is one JSON object, and so is each of your replies, with nothing around it.',
            'To use a tool, reply {"tool": "name", "input": {}}. The next message is its result.',
            'To answer the customer, reply {"answer": "text"}.',
        ]);
    }

    private function toChat(Message $message): array
    {
        return match (true) {
            $message instanceof ToolResultMessage => $message->toolResults->map(fn (ToolResult $result) => [
                'role' => 'user',
                'content' => $this->json(['tool' => $result->name, 'result' => json_decode($result->text()) ?? $result->text()]),
            ])->all(),
            $message instanceof AssistantMessage && $message->toolCalls->isNotEmpty() => $message->toolCalls->map(fn (ToolCall $call) => [
                'role' => 'assistant',
                'content' => $this->json(['tool' => $call->name, 'input' => (object) $call->arguments]),
            ])->all(),
            $message instanceof AssistantMessage => [
                ['role' => 'assistant', 'content' => $this->json(['answer' => $message->content])],
            ],
            default => [['role' => 'user', 'content' => $this->json(['customer' => $message->content])]],
        };
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
