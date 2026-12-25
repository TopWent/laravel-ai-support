@php($sources = $message->sources())
<div @class([
    'w-fit max-w-[85%] rounded-xl px-4 py-2.5',
    $message->role === 'user' ? 'ms-auto bg-accent text-accent-foreground' : 'bg-zinc-100',
])>
    <div class="whitespace-pre-line wrap-anywhere">@foreach ($message->segments as $segment)<span>{{ $segment['text'] }}@foreach ($segment['sources'] as $source)<sup class="ms-0.5 font-semibold text-accent">{{ array_search($source, $sources) + 1 }}</sup>@endforeach</span>@endforeach</div>
    @if ($sources)
        <ol class="mt-2 list-decimal border-t border-zinc-200 ps-5 pt-2 text-sm">
            @foreach ($sources as $source)
                <li><flux:link :href="url($source['url'])" external>{{ $source['title'] }}</flux:link></li>
            @endforeach
        </ol>
    @endif
</div>
