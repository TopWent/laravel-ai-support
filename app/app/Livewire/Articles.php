<?php

namespace App\Livewire;

use App\Models\Article;
use App\Models\AuditEntry;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Help articles')]
class Articles extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $editing = null;

    #[Locked]
    public array $original = [];

    public string $title = '';

    public string $body = '';

    public bool $published = true;

    public function edit(int $id): void
    {
        $article = Article::findOrFail($id);
        $this->editing = $id;
        $this->original = $article->only('title', 'body', 'published');
        $this->fill($this->original);
    }

    public function save(): void
    {
        $data = $this->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:50000'],
            'published' => ['boolean'],
        ]);
        DB::transaction(function () use ($data) {
            $article = Article::lockForUpdate()->findOrFail($this->editing);
            if ($article->only('title', 'body', 'published') !== $this->original) {
                throw ValidationException::withMessages([
                    'body' => 'Someone else has changed this article. Copy your text, cancel and open it again.',
                ]);
            }
            $article->update($data);
            AuditEntry::record(auth()->user(), 'article.updated', $article);
        });
        $this->resetExcept('paginators');
    }

    public function cancel(): void
    {
        $this->resetExcept('paginators');
        $this->resetValidation();
    }

    public function render(): View
    {
        return view('livewire.articles', [
            'articles' => Article::with('ingestion')
                ->orderBy('title')
                ->orderBy('id')
                ->paginate(30, ['id', 'slug', 'title', 'published']),
        ]);
    }
}
