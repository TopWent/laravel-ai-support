<?php

namespace App\Assistant;

use App\Enums\MessageStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModelRequest;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Responses\Data\FinishReason;

class Assistant
{
    public function ask(Conversation $conversation, string $text): Message
    {
        return DB::transaction(function () use ($conversation, $text) {
            $conversation->messages()->create([
                'role' => 'user',
                'status' => MessageStatus::Done,
                'segments' => [['text' => $text, 'sources' => []]],
            ]);

            return $conversation->messages()->create(['role' => 'assistant', 'status' => MessageStatus::Working]);
        });
    }

    public function answer(Message $reply): void
    {
        $conversation = $reply->conversation;
        if ($this->spentTodayUsd() >= config('assistant.daily_budget_usd')
            || $this->spentTodayUsd($conversation->user) >= config('assistant.daily_budget_per_customer_usd')) {
            $reply->giveUp('The daily limit for the assistant was reached.');

            return;
        }

        $messages = $conversation->messages()->with('modelRequests')->where('id', '<', $reply->id)->reorder('id', 'desc')->get();
        $agent = new SupportAgent($reply, history: $messages->skip(1));
        $models = collect($this->models())->sortBy(fn (string $model, string $provider) => Cache::has("provider-down:{$provider}"));

        try {
            $answer = $agent->prompt($messages->firstOrFail()->text(), provider: $models->all());
        } catch (AiException) {
            $reply->giveUp('No model could answer.');

            return;
        }

        if ($answer->steps->last()?->finishReason !== FinishReason::Stop) {
            $reply->giveUp('The assistant needed too many steps.');

            return;
        }

        $reply->update([
            'status' => MessageStatus::Done,
            'segments' => Citations::parse($answer->text, $this->articlesFound($conversation)),
        ]);
    }

    /** @return array<string, string> */
    public function models(): array
    {
        $models = array_filter(
            config('assistant.models'),
            fn (string $provider) => (bool) config("ai.providers.{$provider}.key"),
            ARRAY_FILTER_USE_KEY,
        );

        return $models === [] && config('app.demo') ? ['demo' => 'demo-rules'] : $models;
    }

    /** @return array<string, string> */
    private function articlesFound(Conversation $conversation): array
    {
        return $conversation->toolCalls()->where('name', 'search_help')
            ->pluck('output')->pluck('passages')->collapse()->pluck('title', 'article')->all();
    }

    private function spentTodayUsd(?User $customer = null): float
    {
        return ModelRequest::where('created_at', '>=', today(config('app.shop_timezone'))->utc())
            ->when($customer, fn ($query, User $customer) => $query
                ->whereHas('message.conversation', fn ($query) => $query->whereBelongsTo($customer)))
            ->sum('cost_microusd') / 1_000_000;
    }
}
