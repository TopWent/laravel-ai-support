<x-layouts::app>
    <section class="card">
        <h1>Conversations</h1>
        <table>
            <thead><tr><th>#</th><th>Customer</th><th>Started</th><th>Needs a person</th><th class="number">Cost</th></tr></thead>
            @forelse ($conversations as $conversation)
                <tr>
                    <td><a href="{{ route('conversation', $conversation) }}">{{ $conversation->id }}</a></td>
                    <td>{{ $conversation->user->name }}</td>
                    <td>{{ $conversation->created_at->diffForHumans() }}</td>
                    <td>{{ $conversation->hand_off_reason }}</td>
                    <td class="number">${{ number_format($conversation->cost_microusd / 1_000_000, 4) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">No conversations yet.</td></tr>
            @endforelse
        </table>
        <p>
            @if ($conversations->previousPageUrl()) <a href="{{ $conversations->previousPageUrl() }}">Newer</a> @endif
            @if ($conversations->nextPageUrl()) <a href="{{ $conversations->nextPageUrl() }}">Older</a> @endif
        </p>
    </section>
</x-layouts::app>
