<x-layouts::app>
    <section class="card">
        <h1>{{ $conversation->user->name }}</h1>
        <p class="muted">
            {{ $conversation->modelRequests->count() }} model requests,
            {{ number_format($conversation->modelRequests->sum('duration_ms') / 1000, 1) }} s,
            ${{ number_format($conversation->modelRequests->sum('cost_microusd') / 1_000_000, 4) }}
        </p>
        @if ($conversation->hand_off_reason) <p class="banner">Needs a person: {{ $conversation->hand_off_reason }}</p> @endif

        @foreach ($conversation->messages as $message)
            @foreach ($message->toolCalls as $call)
                <details @class(['tool', 'failed' => $call->is_error])>
                    <summary><code>{{ $call->name }}</code> {{ json_encode($call->input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }} <small>{{ $call->duration_ms }} ms</small></summary>
                    <pre>{{ json_encode($call->output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                </details>
            @endforeach
            @include('message')
        @endforeach
    </section>
</x-layouts::app>
