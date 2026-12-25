<?php

namespace Tests;

use App\Assistant\ModelClient;
use App\Models\Article;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        $this->scriptModel([]);
    }

    protected function scriptModel(array $steps): ScriptedModel
    {
        $model = new ScriptedModel($steps);
        $this->app->instance(ModelClient::class, $model);

        return $model;
    }

    protected static function toolCall(string $tool, array $input): array
    {
        return ['type' => 'tool_use', 'id' => 'toolu_'.bin2hex(random_bytes(4)), 'name' => $tool, 'input' => $input];
    }

    protected static function refundCall(string $orderNumber, string $sku, int $quantity = 1, string $reason = 'damaged'): array
    {
        return self::toolCall('request_refund', [
            'order_number' => $orderNumber,
            'items' => [['sku' => $sku, 'quantity' => $quantity]],
            'reason' => $reason,
        ]);
    }

    protected static function say(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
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
