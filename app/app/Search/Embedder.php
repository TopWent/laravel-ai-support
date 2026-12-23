<?php

namespace App\Search;

use Illuminate\Support\Facades\Http;

class Embedder
{
    private const QUERY_PREFIX = 'Represent this sentence for searching relevant passages: ';

    public function __construct(private string $url) {}

    public function embedQuery(string $question): string
    {
        $vector = Http::timeout(10)->retry(2, 200)
            ->post("{$this->url}/v1/embeddings", ['input' => self::QUERY_PREFIX.$question, 'model' => 'default'])
            ->throw()
            ->json('data.0.embedding');

        return json_encode($vector, JSON_THROW_ON_ERROR);
    }
}
