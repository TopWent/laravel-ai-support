<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\SessionController;
use App\Livewire\Articles;
use App\Livewire\Chat;
use App\Livewire\RefundQueue;
use Illuminate\Support\Facades\Route;

Route::pattern('conversation', '\d{1,18}');

Route::get('/login', [SessionController::class, 'create'])->name('login');
Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1');
Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');

Route::get('/help/{article}', [ArticleController::class, 'show'])
    ->middleware('cache.headers:no_store')
    ->name('article');

Route::middleware(['auth', 'cache.headers:no_store'])->group(function () {
    Route::livewire('/', Chat::class)->name('chat');

    Route::middleware('can:staff')->prefix('staff')->group(function () {
        Route::livewire('/refunds', RefundQueue::class)->name('refunds');
        Route::livewire('/articles', Articles::class)->name('articles');
        Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations');
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
        Route::post('/conversations/{conversation}/answered', [ConversationController::class, 'markAnswered'])
            ->name('conversations.answered');
    });
});
