<?php

namespace App\Search;

use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\Http;

class Embedder
{
    private const QUERY_PREFIX = 'Represent this sentence for searching relevant passages: ';

    public function __construct(#[Config('assistant.embeddings_url')] private string $url) {}

    public function embedQuery(string $question): array
    {
        return Http::timeout(10)->retry(2, 200)
            ->post("{$this->url}/v1/embeddings", ['input' => self::QUERY_PREFIX.$question, 'model' => 'default'])
            ->json('data.0.embedding');
    }
}
