@use('App\Enums\MessageStatus')
<div class="grid items-start gap-6 lg:grid-cols-[1fr_20rem]">
    <flux:card class="min-w-0 space-y-4">
        <div class="flex items-center justify-between">
            <flux:heading size="lg" level="1">Support</flux:heading>
            <flux:button size="sm" variant="ghost" icon="plus" wire:click="startOver">New conversation</flux:button>
        </div>

        <div class="flex h-[calc(100dvh-24rem)] min-h-64 flex-col-reverse overflow-y-auto" aria-live="polite">
            <div class="mb-auto space-y-3">
                @if ($messages->isEmpty())
                    <flux:text>Ask about an order, a refund, or how something works.</flux:text>
                    <div class="flex flex-wrap gap-2">
                        @foreach ([
                            'How long is shipping to Canada?',
                            'My Aurora shows E4',
                            'Where is order NB-1002?',
                            'Refund NB-1001, it arrived damaged',
                        ] as $example)
                            <flux:button size="sm" wire:click="$set('text', {{ Js::from($example) }})">{{ $example }}</flux:button>
                        @endforeach
                    </div>
                @endif
                @foreach ($messages as $message)
                    <div wire:key="{{ $message->id }}">
                        @if ($message->status === MessageStatus::Working)
                            <div wire:poll.700ms class="flex items-center gap-2 text-zinc-500">
                                <flux:icon.loading variant="mini" />
                                {{ match ($message->toolCalls->last()?->name) {
                                    'search_help' => 'Reading the help center...',
                                    'list_orders', 'get_order' => 'Looking at your orders...',
                                    'request_refund' => 'Sending the refund request...',
                                    default => 'Thinking...',
                                } }}
                            </div>
                        @else
                            @include('message')
                        @endif
                    </div>
                @endforeach
                @foreach ($conversation->refunds ?? [] as $refund)
                    <div wire:key="refund-{{ $refund->id }}" @unless ($refund->status->isFinal()) wire:poll.5s @endunless>
                        <flux:card size="sm" class="flex items-center justify-between gap-3">
                            <flux:heading>
                                Refund of {{ Number::currency($refund->amount_cents / 100) }} for {{ $refund->order->number }}
                            </flux:heading>
                            <flux:badge size="sm" :color="$refund->status->color()">{{ $refund->status->label() }}</flux:badge>
                        </flux:card>
                    </div>
                @endforeach
            </div>
        </div>

        <form wire:submit="send">
            <flux:input.group>
                <flux:input wire:model="text" maxlength="2000" placeholder="Write a message" aria-label="Message" autocomplete="off" />
                <flux:button type="submit" variant="primary" loading :disabled="$waiting">Send</flux:button>
            </flux:input.group>
            <flux:error name="text" />
        </form>
    </flux:card>

    <flux:card class="space-y-4">
        <flux:heading level="2">Recent orders</flux:heading>
        @forelse ($orders as $order)
            <flux:separator variant="subtle" />
            <div>
                <div class="flex items-center gap-2">
                    <flux:heading>{{ $order->number }}</flux:heading>
                    <flux:badge size="sm">{{ $order->status->value }}</flux:badge>
                    <flux:text class="ms-auto">{{ Number::currency($order->totalCents() / 100) }}</flux:text>
                </div>
                <flux:text size="sm">{{ $order->items->pluck('name')->join(', ') }}</flux:text>
            </div>
        @empty
            <flux:text>No orders yet.</flux:text>
        @endforelse
    </flux:card>
</div>
