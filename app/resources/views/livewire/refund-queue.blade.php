@use('App\Enums\RefundStatus')
<flux:card class="space-y-6" wire:poll.3s>
    <flux:heading size="lg" level="1">Refund requests</flux:heading>
    <flux:table>
        <flux:table.columns>
            <flux:table.column>Order</flux:table.column>
            <flux:table.column>Customer</flux:table.column>
            <flux:table.column>Items</flux:table.column>
            <flux:table.column>Reason</flux:table.column>
            <flux:table.column align="end">Amount</flux:table.column>
            <flux:table.column class="relative"><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($pending as $refund)
                <flux:table.row :key="$refund->id">
                    <flux:table.cell>
                        <flux:heading>{{ $refund->order->number }}</flux:heading>
                        delivered {{ $refund->order->delivered_at?->diffForHumans() }}
                    </flux:table.cell>
                    <flux:table.cell>{{ $refund->order->user->name }}</flux:table.cell>
                    <flux:table.cell>
                        @foreach ($refund->items as $item)
                            <div>{{ $item->quantity }} × {{ $item->orderItem->name }}</div>
                        @endforeach
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $refund->reason->label() }}
                        @if ($refund->status === RefundStatus::PaymentFailed)
                            <div>
                                <flux:badge size="sm" :color="$refund->status->color()">{{ $refund->status->label() }}</flux:badge>
                            </div>
                        @endif
                        @if ($refund->conversation_id)
                            <div>
                                <flux:link :href="route('conversations.show', $refund->conversation_id)">Read the conversation</flux:link>
                            </div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell variant="strong" align="end">{{ Number::currency($refund->amount_cents / 100) }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @can('decide', $refund)
                            <flux:button
                                size="sm"
                                variant="primary"
                                wire:click="decide({{ $refund->id }}, true)"
                                wire:confirm="Pay {{ Number::currency($refund->amount_cents / 100) }} to {{ $refund->order->user->name }}?"
                            >
                                {{ $refund->status === RefundStatus::Pending ? 'Approve' : 'Pay again' }}
                            </flux:button>
                            @if ($refund->status === RefundStatus::Pending)
                                <flux:button size="sm" wire:click="decide({{ $refund->id }}, false)">Decline</flux:button>
                            @endif
                        @else
                            Your own order
                        @endcan
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">Nothing to review.</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($decided->isNotEmpty())
        <flux:heading level="2">Decided</flux:heading>
        <flux:table>
            <flux:table.rows>
                @foreach ($decided as $refund)
                    <flux:table.row :key="$refund->id">
                        <flux:table.cell variant="strong">{{ $refund->order->number }}</flux:table.cell>
                        <flux:table.cell>{{ $refund->order->user->name }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Number::currency($refund->amount_cents / 100) }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$refund->status->color()">{{ $refund->status->label() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>{{ $refund->provider_reference }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:card>
