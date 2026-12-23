<?php

use App\Http\Controllers\SessionController;
use App\Livewire\Articles;
use App\Livewire\Chat;
use App\Livewire\RefundQueue;
use App\Models\Article;
use App\Models\Conversation;
use Illuminate\Support\Facades\Route;

Route::get('/login', [SessionController::class, 'create'])->name('login');
Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1');
Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');

Route::get('/help/{article}', function (Article $article) {
    abort_unless($article->published, 404);

    return view('article', ['article' => $article]);
})->name('article');

Route::middleware('auth')->group(function () {
    Route::livewire('/', Chat::class)->name('chat');

    Route::middleware('can:staff')->prefix('staff')->group(function () {
        Route::livewire('/refunds', RefundQueue::class)->name('refunds');
        Route::livewire('/articles', Articles::class)->name('articles');
        Route::get('/conversations', fn () => view('conversations', [
            'conversations' => Conversation::with('user')
                ->withSum('modelRequests as cost_microusd', 'cost_microusd')
                ->latest('id')->simplePaginate(30),
        ]))->name('conversations');
        Route::get('/conversations/{conversation}', fn (Conversation $conversation) => view('conversation', [
            'conversation' => $conversation->load(['user', 'messages.toolCalls', 'modelRequests']),
        ]))->name('conversation');
    });
});
