@php($sources = $message->sources())
<div class="message {{ $message->role }}">
    <div class="text">@foreach ($message->segments as $segment){{ $segment['text'] }}@foreach ($segment['sources'] as $source)<sup>{{ array_search($source, $sources) + 1 }}</sup>@endforeach @endforeach</div>
    @if ($sources)
        <ol class="sources">
            @foreach ($sources as $source)
                <li><a href="{{ url($source['url']) }}" target="_blank">{{ $source['title'] }}</a></li>
            @endforeach
        </ol>
    @endif
</div>
