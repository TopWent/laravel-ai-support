<section class="card">
    <h1>Help articles</h1>
    @if ($editing)
        <form wire:submit="save">
            <label>Title <input wire:model="title"></label>
            <label>Text <textarea wire:model="body" rows="18"></textarea></label>
            <label class="check"><input type="checkbox" wire:model="published"> Published</label>
            @foreach ($errors->all() as $error) <p class="error">{{ $error }}</p> @endforeach
            <button>Save</button>
            <button type="button" class="secondary" wire:click="cancel">Cancel</button>
        </form>
    @else
        <table wire:poll.1s>
            <thead><tr><th>Title</th><th>Search index</th><th></th></tr></thead>
            @foreach ($articles as $article)
                <tr wire:key="{{ $article->id }}">
                    <td><a href="{{ route('article', $article) }}">{{ $article->title }}</a> @unless ($article->published) <small class="muted">hidden</small> @endunless</td>
                    <td>
                        @if ($article->ingestion->isCurrent())
                            <span class="status completed">Up to date</span>
                        @elseif ($article->ingestion->last_error)
                            <span class="status rejected" title="{{ $article->ingestion->last_error }}">Failing</span>
                        @else
                            <span class="status pending">Updating</span>
                        @endif
                    </td>
                    <td><button class="link" wire:click="edit({{ $article->id }})">Edit</button></td>
                </tr>
            @endforeach
        </table>
    @endif
</section>
