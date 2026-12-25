<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Search\HelpSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HelpSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_closest_passages_come_first(): void
    {
        self::article('far', 'Gift cards never expire.', axis: 1);
        self::article('close', 'Packages to the north take a week.', axis: 2);
        self::questionPointsTo(2);

        $passages = app(HelpSearch::class)->search('How long to Alaska?');

        $this->assertSame(['close', 'far'], array_column($passages, 'slug'));
        Http::assertSent(fn (Request $request) => $request['input']
            === 'Represent this sentence for searching relevant passages: How long to Alaska?');
    }

    public function test_hidden_articles_are_not_found(): void
    {
        self::article('draft', 'Secret sale on Monday.', axis: 1, published: false);
        self::questionPointsTo(1);

        $this->assertSame([], app(HelpSearch::class)->search('secret sale'));
    }

    public function test_the_index_is_told_about_changes_that_matter(): void
    {
        $article = Article::create(['slug' => 'a', 'title' => 'A', 'body' => 'one']);
        $version = fn () => DB::table('article_ingestions')->where('article_id', $article->id)->value('version');
        $this->assertSame(1, $version());

        $article->update(['published' => false]);
        $this->assertSame(1, $version());

        Article::query()->update(['body' => 'two']);
        $this->assertSame(2, $version());
    }
}
