<?php

namespace App\Assistant;

use App\Enums\MessageStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModelRequest;
use App\Models\User;
use Illuminate\Support\Benchmark;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class Assistant
{
    public function __construct(private Toolbox $tools) {}

    public function ask(Conversation $conversation, string $text): Message
    {
        return DB::transaction(function () use ($conversation, $text) {
            // Claude rejects old thinking blocks if the prompt or the tools change.
            if (! $conversation->instructions) {
                $conversation->update([
                    'instructions' => File::get(resource_path('prompts/support.md')),
                    'tools' => $this->tools->definitions(),
                ]);
            }

            $conversation->messages()->create([
                'role' => 'user',
                'status' => MessageStatus::Done,
                'segments' => [['text' => $text, 'sources' => []]],
                'turns' => [['role' => 'user', 'content' => $text]],
            ]);

            return $conversation->messages()->create(['role' => 'assistant', 'status' => MessageStatus::Working]);
        });
    }

    public function answer(Message $reply, ModelClient $model): void
    {
        if ($this->spentTodayUsd() >= config('assistant.daily_budget_usd')
            || $this->spentTodayUsd($reply->conversation->user) >= config('assistant.daily_budget_per_customer_usd')) {
            $reply->giveUp('The daily limit for the assistant was reached.');

            return;
        }

        $history = $this->history($reply);
        $turns = [];

        for ($step = 0; $step < config('assistant.max_steps'); $step++) {
            $answer = $this->send($model, $reply, [...$history, ...$turns]);
            $segments = $this->segments($answer);

            $afterTools = is_array(end($turns)['content'] ?? null);
            if ($answer->stopReason === 'end_turn' && $segments === [] && $afterTools) {
                $turns[] = ['role' => 'user', 'content' => 'Please continue.'];

                continue;
            }
            $turns[] = $answer->turn();

            if ($answer->stopReason === 'end_turn' && $segments !== []) {
                $reply->update(['status' => MessageStatus::Done, 'segments' => $segments, 'turns' => $turns]);

                return;
            }

            if ($answer->stopReason !== 'tool_use') {
                DB::transaction(function () use ($reply, $answer) {
                    $reply->giveUp("The model gave no answer ({$answer->stopReason}).");
                    if ($answer->stopReason === 'refusal') {
                        $this->forgetQuestion($reply);
                    }
                });

                return;
            }

            $turns[] = ['role' => 'user', 'content' => array_map(
                fn (array $use) => $this->runTool($reply, $use),
                $answer->toolUses(),
            )];
            $reply->update(['turns' => $turns]);
        }

        $reply->giveUp('The assistant needed too many steps.');
    }

    private function history(Message $reply): array
    {
        $earlier = $reply->conversation->messages()->where('id', '<', $reply->id)->get();

        return array_merge(...$earlier->map(fn (Message $message) => $message->turns)->values()->all());
    }

    private function forgetQuestion(Message $reply): void
    {
        $question = $reply->conversation->messages()->where('id', '<', $reply->id)->reorder('id', 'desc')->first();
        $question?->update(['turns' => []]);
        $reply->update(['turns' => []]);
    }

    private function send(ModelClient $model, Message $reply, array $turns): ModelReply
    {
        $conversation = $reply->conversation;
        [$answer, $ms] = Benchmark::value(fn () => $model->send($conversation->instructions, $conversation->tools, $turns));

        ModelRequest::create([
            'message_id' => $reply->id,
            'model' => $answer->model,
            'stop_reason' => $answer->stopReason,
            'input_tokens' => $answer->inputTokens,
            'output_tokens' => $answer->outputTokens,
            'cache_read_tokens' => $answer->cacheReadTokens,
            'cache_write_tokens' => $answer->cacheWriteTokens,
            'cost_microusd' => $answer->costMicroUsd(),
            'duration_ms' => (int) $ms,
        ]);

        return $answer;
    }

    private function runTool(Message $reply, array $use): array
    {
        [$result, $ms] = Benchmark::value(fn () => $this->tools->run($use['name'], $reply->conversation, $use['input']));

        $reply->toolCalls()->create([
            'name' => $use['name'],
            'input' => $use['input'],
            'output' => $result->content,
            'is_error' => $result->isError,
            'duration_ms' => (int) $ms,
        ]);

        return [
            'type' => 'tool_result',
            'tool_use_id' => $use['id'],
            'content' => $result->content,
            'is_error' => $result->isError,
        ];
    }

    private function segments(ModelReply $answer): array
    {
        $segments = [];
        foreach ($answer->content as $block) {
            if ($block['type'] === 'text' && $block['text'] !== '') {
                $segments[] = ['text' => $block['text'], 'sources' => array_values(array_unique(array_map(
                    fn (array $citation) => ['title' => $citation['title'], 'url' => $citation['source']],
                    $block['citations'] ?? [],
                ), SORT_REGULAR))];
            }
        }

        return trim(implode('', array_column($segments, 'text'))) === '' ? [] : $segments;
    }

    private function spentTodayUsd(?User $customer = null): float
    {
        return ModelRequest::where('created_at', '>=', today())
            ->when($customer, fn ($query, User $customer) => $query
                ->whereHas('message.conversation', fn ($query) => $query->whereBelongsTo($customer)))
            ->sum('cost_microusd') / 1_000_000;
    }
}
