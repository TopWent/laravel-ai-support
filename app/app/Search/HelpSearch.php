<?php

namespace App\Search;

use Illuminate\Support\Facades\DB;

class HelpSearch
{
    public const PASSAGES = 5;

    public function __construct(private Embedder $embedder, private float $minSimilarity) {}

    public function search(string $question): array
    {
        $passages = $this->closest($question);

        return $passages !== [] && $passages[0]->similarity >= $this->minSimilarity ? $passages : [];
    }

    public function closest(string $question): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT a.slug, a.title, c.heading, c.content, 1 - (c.embedding <=> :vector::vector) AS similarity
            FROM article_chunks c JOIN articles a ON a.id = c.article_id
            WHERE a.published
            ORDER BY similarity DESC, c.id
            LIMIT :limit
            SQL, ['vector' => $this->embedder->embedQuery($question), 'limit' => self::PASSAGES]);

        return array_map(
            fn (\stdClass $r) => new Passage($r->slug, $r->title, $r->heading, $r->content, (float) $r->similarity),
            $rows,
        );
    }
}
