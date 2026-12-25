<x-layouts::app :title="$article->title">
    <flux:card class="mx-auto max-w-3xl">
        <article class="prose prose-zinc">
            <h1>{{ $article->title }}</h1>
            {!! Str::markdown($article->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
        </article>
    </flux:card>
</x-layouts::app>
