<?php

namespace App\Search;

use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\DB;

class HelpSearch
{
    public const PASSAGES = 4;

    public function __construct(
        private Embedder $embedder,
        #[Config('assistant.min_similarity')] private float $minSimilarity,
    ) {}

    public function search(string $question): array
    {
        $rows = DB::table('article_chunks')
            ->join('articles', 'articles.id', '=', 'article_chunks.article_id')
            ->where('published', true)
            ->select('slug', 'title', 'heading', 'content')
            ->selectVectorDistance('embedding', $this->embedder->embedQuery($question), as: 'distance')
            ->orderBy('distance')
            ->orderBy('article_chunks.id')
            ->limit(self::PASSAGES)
            ->get();

        if ($rows->isEmpty() || 1 - $rows[0]->distance < $this->minSimilarity) {
            return [];
        }

        return $rows->map(fn (\stdClass $r) => new Passage($r->slug, $r->title, $r->heading, $r->content))->all();
    }
}
