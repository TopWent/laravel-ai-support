<?php

namespace App\Assistant\Providers;

use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;

class DemoModel extends TextOnlyProvider
{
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
        $question = (string) collect($messages)->whereInstanceOf(UserMessage::class)->last()?->content;
        $last = end($messages);
        $before = $messages[count($messages) - 2] ?? null;
        $offered = $before instanceof AssistantMessage && str_contains((string) $before->content, 'pass this to a person');

        $reply = $last instanceof ToolResultMessage
            ? $this->nextStep($question, json_decode((string) $last->toolResults->first()?->text(), true))
            : $this->firstStep($question, $offered);

        return new StepResponse(
            text: is_string($reply) ? $reply : '',
            toolCalls: is_string($reply) ? [] : [$reply],
            finishReason: is_string($reply) ? FinishReason::Stop : FinishReason::ToolCalls,
            usage: new TextUsage,
            meta: new Meta($this->name(), $model),
        );
    }

    private function firstStep(string $question, bool $offered): ToolCall
    {
        $order = Str::match('/\bNB-\d+/i', $question);
        $wantsPerson = Str::isMatch('/\b(human|person|agent)\b/i', $question)
            || ($offered && Str::isMatch('/^(yes|sure|ok)\b/i', $question));

        return match (true) {
            $order !== '' => $this->call('get_order', ['order_number' => $order]),
            $wantsPerson => $this->call('hand_off', ['reason' => 'The customer asked for a person.']),
            Str::isMatch('/\bmy (last |recent )?orders?\b/i', $question) => $this->call('list_orders'),
            default => $this->call('search_help', ['query' => Str::substr($question, 0, 500)]),
        };
    }

    private function nextStep(string $question, array $result): ToolCall|string
    {
        return match (true) {
            isset($result['error']) => $result['error'],
            isset($result['passages']) => trim(Str::after($result['passages'][0]['text'], "\n"))
                ." [{$result['passages'][0]['article']}]",
            isset($result['items']) && $this->wantsRefund($question) => $this->call('request_refund', [
                'order_number' => $result['number'],
                'items' => array_map(
                    fn (array $item) => ['sku' => $item['sku'], 'quantity' => $item['quantity']],
                    $this->named($question, $result['items']),
                ),
                'reason' => Str::isMatch('/broken|damaged|crack|bent/i', $question) ? 'damaged' : 'changed_mind',
            ]),
            isset($result['items']) => "Order {$result['number']} is {$result['status']}."
                .($result['tracking_number'] ? " The tracking number is {$result['tracking_number']}." : ''),
            ($result['orders'] ?? null) === [] => 'You have no orders yet.',
            isset($result['orders']) => "Your recent orders:\n".implode("\n", array_map(
                fn (array $order) => "{$order['number']}: {$order['status']}, \${$order['total_usd']}",
                $result['orders'],
            )),
            isset($result['amount_usd']) => "I have sent a refund request for \${$result['amount_usd']}. A person on our team will review it.",
            isset($result['result']) => "I don't know, and the help center doesn't say. Would you like me to pass this to a person?",
            default => $result['status'],
        };
    }

    private function wantsRefund(string $question): bool
    {
        return Str::isMatch('/(refund|money back)[^?]*$/i', $question)
            && ! Str::isMatch("/(not|n[’']?t) want (a|the|any) refund/iu", $question);
    }

    private function named(string $question, array $items): array
    {
        $named = array_filter(
            $items,
            fn (array $item) => Str::contains($question, Str::matchAll('/[a-z]{4,}/i', $item['name']), ignoreCase: true),
        );

        return array_values($named ?: $items);
    }

    private function call(string $tool, array $input = []): ToolCall
    {
        return new ToolCall(Str::random(9), $tool, $input);
    }
}
