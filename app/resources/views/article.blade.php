<x-layouts::app>
    <article class="card">
        <h1>{{ $article->title }}</h1>
        {!! Str::markdown($article->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
    </article>
</x-layouts::app>
