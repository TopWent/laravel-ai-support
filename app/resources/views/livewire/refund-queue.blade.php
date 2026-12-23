<section class="card" wire:poll.3s>
    <h1>Refund requests</h1>
    @error('refund') <p class="error">{{ $message }}</p> @enderror
    <table>
        <thead><tr><th>Order</th><th>Customer</th><th>Items</th><th>Reason</th><th class="number">Amount</th><th></th></tr></thead>
        <tbody>
            @forelse ($pending as $refund)
                <tr wire:key="{{ $refund->id }}">
                    <td>{{ $refund->order->number }}<br><small class="muted">delivered {{ $refund->order->delivered_at?->diffForHumans() }}</small></td>
                    <td>{{ $refund->order->user->name }}</td>
                    <td>@foreach ($refund->items as $item) {{ $item->quantity }} × {{ $item->orderItem->name }}<br> @endforeach</td>
                    <td>{{ $refund->reason->label() }}
                        @if ($refund->conversation_id) <br><a href="{{ route('conversation', $refund->conversation_id) }}">Read the conversation</a> @endif</td>
                    <td class="number">{{ Number::currency($refund->amount_cents / 100) }}</td>
                    <td class="actions">
                        @can('decide', $refund)
                            <button wire:click="decide({{ $refund->id }}, true)" wire:confirm="Pay {{ Number::currency($refund->amount_cents / 100) }} to {{ $refund->order->user->name }}?">Approve</button>
                            <button class="secondary" wire:click="decide({{ $refund->id }}, false)">Decline</button>
                        @else
                            <small class="muted">Your own order</small>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Nothing to review.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($decided->isNotEmpty())
        <h2>Decided</h2>
        <table>
            @foreach ($decided as $refund)
                <tr wire:key="{{ $refund->id }}">
                    <td>{{ $refund->order->number }}</td>
                    <td>{{ $refund->order->user->name }}</td>
                    <td class="number">{{ Number::currency($refund->amount_cents / 100) }}</td>
                    <td><x-refund-status :status="$refund->status" /></td>
                    <td class="muted">{{ $refund->provider_reference }}</td>
                </tr>
            @endforeach
        </table>
    @endif
</section>
