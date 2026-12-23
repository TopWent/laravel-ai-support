<?php

namespace App\Assistant;

use App\Enums\MessageStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModelRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class Assistant
{
    private const HANDED_OFF = 'I could not finish this one, so I have passed it to our support team. They will reply by email within one working day.';

    public function __construct(private ModelClient $model, private Toolbox $tools) {}

    public function ask(Conversation $conversation, string $text): Message
    {
        return DB::transaction(function () use ($conversation, $text) {
            // The API rejects earlier thinking blocks once the prompt or the tools change,
            // so a conversation keeps the ones it started with, even after a release.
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

    public function answer(Message $reply): void
    {
        if ($this->spentTodayUsd() >= config('assistant.daily_budget_usd')) {
            $this->giveUp($reply, 'The daily limit for the assistant was reached.');

            return;
        }

        $history = $this->history($reply);
        $turns = [];

        for ($step = 0; $step < config('assistant.max_steps'); $step++) {
            $answer = $this->send($reply, [...$history, ...$turns]);
            $turns[] = ['role' => 'assistant', 'content' => $answer->content];

            if ($answer->stopReason === 'end_turn') {
                $reply->update([
                    'status' => MessageStatus::Done,
                    'segments' => $this->segments($answer),
                    'turns' => $turns,
                ]);

                return;
            }

            if ($answer->stopReason !== 'tool_use') {
                $this->giveUp($reply, "The model stopped with \"{$answer->stopReason}\".");

                return;
            }

            $turns[] = ['role' => 'user', 'content' => array_map(
                fn (array $use) => $this->runTool($reply, $use),
                $answer->toolUses(),
            )];
        }

        $this->giveUp($reply, 'The assistant needed too many steps.');
    }

    private function history(Message $reply): array
    {
        $earlier = $reply->conversation->messages()->where('id', '<', $reply->id)->get();

        return array_merge(...$earlier->map(fn (Message $message) => $message->turns)->values()->all());
    }

    private function send(Message $reply, array $turns): ModelReply
    {
        $conversation = $reply->conversation;
        $start = hrtime(true);
        $answer = $this->model->send($conversation->instructions, $conversation->tools, $turns);

        ModelRequest::create([
            'message_id' => $reply->id,
            'model' => $answer->model,
            'stop_reason' => $answer->stopReason,
            'input_tokens' => $answer->inputTokens,
            'output_tokens' => $answer->outputTokens,
            'cache_read_tokens' => $answer->cacheReadTokens,
            'cache_write_tokens' => $answer->cacheWriteTokens,
            'cost_microusd' => $answer->costMicroUsd(),
            'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
        ]);

        return $answer;
    }

    private function runTool(Message $reply, array $use): array
    {
        $start = hrtime(true);
        $result = $this->tools->run($use['name'], $reply->conversation, $use['input']);

        $reply->toolCalls()->create([
            'name' => $use['name'],
            'input' => $use['input'],
            'output' => $result->content,
            'is_error' => $result->isError,
            'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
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
            if ($block['type'] === 'text') {
                $segments[] = ['text' => $block['text'], 'sources' => array_values(array_unique(array_map(
                    fn (array $citation) => ['title' => $citation['title'], 'url' => $citation['source']],
                    $block['citations'] ?? [],
                ), SORT_REGULAR))];
            }
        }

        return $segments;
    }

    public function giveUp(Message $reply, string $reason): void
    {
        $reply->conversation->handOff($reason);
        $reply->update([
            'status' => MessageStatus::Failed,
            'segments' => [['text' => self::HANDED_OFF, 'sources' => []]],
        ]);
    }

    private function spentTodayUsd(): float
    {
        return ModelRequest::where('created_at', '>=', today())->sum('cost_microusd') / 1_000_000;
    }
}
