<flux:card class="space-y-6">
    <flux:heading size="lg" level="1">Help articles</flux:heading>
    @if ($editing)
        <form wire:submit="save" class="space-y-6">
            <flux:input wire:model="title" label="Title" />
            <flux:textarea wire:model="body" label="Text" rows="18" />
            <flux:switch wire:model="published" label="Published" align="left" />
            <div class="flex gap-2">
                <flux:button type="submit" variant="primary">Save</flux:button>
                <flux:button wire:click="cancel">Cancel</flux:button>
            </div>
        </form>
    @else
        <flux:table :paginate="$articles" pagination:scroll-to>
            <flux:table.columns>
                <flux:table.column>Title</flux:table.column>
                <flux:table.column>Search index</flux:table.column>
                <flux:table.column class="relative"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($articles as $article)
                    <flux:table.row :key="$article->id">
                        <flux:table.cell>
                            <flux:link :href="route('article', $article)">{{ $article->title }}</flux:link>
                            @unless ($article->published)
                                <flux:badge size="sm">Hidden</flux:badge>
                            @endunless
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($article->ingestion->isCurrent())
                                <flux:badge size="sm" color="green">Up to date</flux:badge>
                            @elseif ($article->ingestion->last_error)
                                <flux:badge size="sm" color="red">Failing</flux:badge>
                                <flux:text size="sm" class="mt-1 line-clamp-2 whitespace-normal">{{ $article->ingestion->last_error }}</flux:text>
                            @else
                                <flux:badge size="sm" color="yellow">Updating</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button size="sm" wire:click="edit({{ $article->id }})">Edit</flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
        @unless ($articles->every(fn ($article) => $article->ingestion->isCurrent()))
            <div wire:poll.2s class="hidden"></div>
        @endunless
    @endif
</flux:card>
