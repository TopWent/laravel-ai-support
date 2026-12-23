<?php

namespace App\Livewire;

use App\Models\Article;
use App\Models\AuditEntry;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class Articles extends Component
{
    #[Locked]
    public ?int $editing = null;

    public string $title = '';

    public string $body = '';

    public bool $published = true;

    public function edit(int $id): void
    {
        $article = Article::findOrFail($id);
        $this->editing = $id;
        $this->fill($article->only('title', 'body', 'published'));
    }

    public function save(): void
    {
        $data = $this->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:50000'],
            'published' => ['boolean'],
        ]);
        $article = Article::findOrFail($this->editing);
        $article->update($data);
        AuditEntry::record(auth()->user(), 'article.updated', $article);
        $this->reset();
    }

    public function cancel(): void
    {
        $this->reset();
    }

    public function render(): View
    {
        return view('livewire.articles', ['articles' => Article::with('ingestion')->orderBy('title')->get()]);
    }
}
