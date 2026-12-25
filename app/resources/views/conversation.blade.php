<x-layouts::app :title="$conversation->user->name">
    <flux:card class="space-y-4">
        <flux:heading size="lg" level="1">{{ $conversation->user->name }}</flux:heading>
        <flux:text>
            <flux:link href="mailto:{{ $conversation->user->email }}">{{ $conversation->user->email }}</flux:link>,
            @foreach ($conversation->modelRequests->countBy('model') as $model => $requests)
                {{ $requests }} × {{ $model }},
            @endforeach
            {{ number_format($conversation->modelRequests->sum('duration_ms') / 1000, 1) }} s,
            ${{ number_format($conversation->modelRequests->sum('cost_microusd') / 1_000_000, 4) }}
        </flux:text>
        @if ($conversation->handed_off_at)
            <flux:callout variant="danger" icon="user" heading="Needs a person" :text="$conversation->hand_off_reason">
                <x-slot name="actions">
                    <form method="post" action="{{ route('conversations.answered', $conversation) }}">
                        @csrf
                        <input type="hidden" name="opened_at" value="{{ $openedAt }}">
                        <flux:button type="submit" size="sm">Mark as answered</flux:button>
                    </form>
                </x-slot>
            </flux:callout>
        @endif

        @foreach ($conversation->messages as $message)
            @foreach ($message->modelRequests->whereNotNull('error') as $request)
                <div class="text-sm text-zinc-500 wrap-anywhere">
                    <flux:badge size="sm" color="red">{{ $request->provider }}</flux:badge>
                    {{ $request->error }} {{ $request->duration_ms }} ms
                </div>
            @endforeach
            @foreach ($message->toolCalls as $call)
                <details class="text-sm text-zinc-500">
                    <summary class="cursor-pointer wrap-anywhere">
                        <flux:badge size="sm" :color="$call->is_error ? 'red' : 'zinc'">{{ $call->name }}</flux:badge>
                        {{ json_encode($call->input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }} {{ $call->duration_ms }} ms
                    </summary>
                    <pre class="mt-2 overflow-x-auto rounded-lg bg-zinc-100 p-3">{{
                        json_encode($call->output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    }}</pre>
                </details>
            @endforeach
            @includeWhen($message->segments, 'message')
        @endforeach
    </flux:card>
</x-layouts::app>
