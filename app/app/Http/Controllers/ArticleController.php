<?php

namespace App\Http\Controllers;

use App\Models\Article;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ArticleController
{
    public function show(Article $article): View
    {
        abort_unless($article->published || Gate::allows('staff'), 404);

        return view('article', ['article' => $article]);
    }
}
