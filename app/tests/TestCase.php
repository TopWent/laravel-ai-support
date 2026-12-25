<?php

namespace Tests;

use App\Assistant\Assistant;
use App\Jobs\AnswerMessage;
use App\Models\Article;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    private ?ResponseSequence $model = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['ai.providers.openrouter.key' => 'test']);
    }

    protected function ask(string $text, ?Conversation $conversation = null): Message
    {
        $conversation ??= User::factory()->create()->conversations()->create();
        $reply = app(Assistant::class)->ask($conversation, $text);
        AnswerMessage::dispatchSync($reply->id);

        return $reply->refresh();
    }

    protected function modelReplies(array ...$replies): void
    {
        $this->model ??= Http::fakeSequence('openrouter.ai/*');
        foreach ($replies as $reply) {
            $this->model->push($reply);
        }
    }

    protected function sentTo(string $host): array
    {
        return Http::recorded(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === $host)
            ->map(fn (array $exchange) => $exchange[0]->data())
            ->values()->all();
    }

    protected function sentToModel(): array
    {
        return array_column($this->sentTo('openrouter.ai'), 'messages');
    }

    protected function lastToolOutput(): string
    {
        return last(last($this->sentToModel()))['content'];
    }

    protected static function say(string $text, string $finishReason = 'stop'): array
    {
        return self::reply(['content' => $text], $finishReason);
    }

    protected static function toolCall(string $tool, array $input = [], string $finishReason = 'tool_calls', ?string $text = null): array
    {
        return self::reply(['content' => $text, 'tool_calls' => [[
            'id' => Str::random(9), 'type' => 'function',
            'function' => ['name' => $tool, 'arguments' => json_encode((object) $input)],
        ]]], $finishReason);
    }

    protected static function refundCall(string $orderNumber, string $sku, int $quantity = 1, string $reason = 'damaged', string $finishReason = 'tool_calls'): array
    {
        return self::toolCall('request_refund', [
            'order_number' => $orderNumber,
            'items' => [['sku' => $sku, 'quantity' => $quantity]],
            'reason' => $reason,
        ], $finishReason);
    }

    private static function reply(array $message, string $finishReason): array
    {
        return [
            'model' => 'mistralai/mistral-5-flash',
            'choices' => [['message' => ['role' => 'assistant', ...$message], 'finish_reason' => $finishReason]],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100, 'cost' => 0.002],
        ];
    }

    protected static function axis(int $axis): array
    {
        return array_replace(array_fill(0, 384, 0.0), [$axis => 1.0]);
    }

    protected static function article(string $slug, string $text, int $axis, bool $published = true): Article
    {
        $article = Article::create(['slug' => $slug, 'title' => ucfirst($slug), 'body' => $text, 'published' => $published]);
        DB::insert('INSERT INTO article_chunks (article_id, position, heading, content, embedding) VALUES (?, 0, ?, ?, ?)', [
            $article->id, ucfirst($slug), $text, json_encode(self::axis($axis)),
        ]);

        return $article;
    }

    protected static function questionPointsTo(int $axis): void
    {
        Http::fake(['embeddings.test/*' => Http::response(['data' => [['index' => 0, 'embedding' => self::axis($axis)]]])]);
    }
}
