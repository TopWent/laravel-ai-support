<?php

namespace App\Assistant;

use App\Assistant\Tools\GetOrder;
use App\Assistant\Tools\HandOff;
use App\Assistant\Tools\ListOrders;
use App\Assistant\Tools\RequestRefund;
use App\Assistant\Tools\SearchHelp;
use App\Models\Message;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;

#[MaxSteps(8)]
#[MaxTokens(3000)]
#[Timeout(40)]
#[RepairToolCalls]
class SupportAgent implements Agent, Conversational, HasMiddleware, HasProviderOptions, HasTools
{
    use Promptable;

    /** @param Collection<int, Message> $history newest first */
    public function __construct(private Message $reply, private Collection $history) {}

    public function instructions(): string
    {
        return File::get(resource_path('prompts/support.md'));
    }

    public function messages(): array
    {
        $tokens = 0;

        return $this->history
            ->chunk(2)
            ->reject(fn (Collection $exchange) => $exchange->contains(fn (Message $message) => $message->wasRefused()))
            ->takeWhile(function (Collection $exchange) use (&$tokens) {
                $tokens += $exchange->sum(fn (Message $message) => strlen($message->text()) / 4);

                return $tokens <= config('assistant.max_history_tokens');
            })
            ->flatten()
            ->reverse()
            ->map(fn (Message $message) => $message->role === 'user'
                ? new UserMessage($message->text())
                : new AssistantMessage(Citations::toText($message->segments)))
            ->values()
            ->all();
    }

    public function tools(): array
    {
        return array_map(
            fn (string $tool) => app($tool, ['reply' => $this->reply]),
            [SearchHelp::class, ListOrders::class, GetOrder::class, RequestRefund::class, HandOff::class],
        );
    }

    public function middleware(): array
    {
        return [new CheckReply($this->reply)];
    }

    public function providerOptions(Lab|string $provider): array
    {
        return match ($provider) {
            Lab::OpenRouter => [
                'reasoning' => ['effort' => 'low'],
                'provider' => ['zdr' => true],
            ],
            Lab::Anthropic => ['output_config' => ['effort' => 'low']],
            'replicate' => ['reasoning_effort' => 'low'],
            default => [],
        };
    }
}
