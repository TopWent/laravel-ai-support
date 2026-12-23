<div class="columns" @if ($waiting) wire:poll.700ms @elseif ($conversation?->refunds->isNotEmpty()) wire:poll.5s @endif>
    <section class="card chat">
        <div class="title">
            <h1>Support</h1>
            <button class="link" wire:click="startOver" @disabled($waiting)>New conversation</button>
        </div>

        <div class="messages" aria-live="polite" x-data x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => $el.scrollTop = $el.scrollHeight).observe($el, {childList: true, subtree: true})">
            @if ($messages->isEmpty())
                <p class="muted">Ask about an order, a refund, or how something works.</p>
                @foreach (['How long does shipping to Canada take?', 'My Aurora shows E4', 'Where is order NB-1002?', 'I want a refund for NB-1001, it arrived damaged'] as $example)
                    <button class="secondary" type="button" wire:click="$set('text', @js($example))">{{ $example }}</button>
                @endforeach
            @endif
            @foreach ($messages as $message)
                <div wire:key="{{ $message->id }}">
                    @if ($message->status === App\Enums\MessageStatus::Working)
                        <div class="message assistant working">
                            {{ match ($message->toolCalls->last()?->name) {
                                'search_help' => 'Reading the help centre…',
                                'list_orders', 'get_order' => 'Looking at your orders…',
                                'request_refund' => 'Sending the refund request…',
                                default => 'Thinking…',
                            } }}
                        </div>
                    @else
                        @include('message')
                    @endif
                </div>
            @endforeach
            @foreach ($conversation->refunds ?? [] as $refund)
                <p class="refund" wire:key="refund-{{ $refund->id }}">
                    <span>Refund of {{ Number::currency($refund->amount_cents / 100) }} for {{ $refund->order->number }}</span>
                    <x-refund-status :status="$refund->status" />
                </p>
            @endforeach
            @if ($conversation?->handed_off_at)
                <p class="muted">A person on our team will follow up by email.</p>
            @endif
        </div>

        <form wire:submit="send">
            <input wire:model="text" maxlength="2000" placeholder="Write a message" aria-label="Message" autocomplete="off">
            <button @disabled($waiting)>Send</button>
        </form>
        @error('text') <p class="error">{{ $message }}</p> @enderror
    </section>

    <aside class="card">
        <h2>Your orders</h2>
        @forelse ($orders as $order)
            <div class="order">
                <strong>{{ $order->number }}</strong> <span class="muted">{{ $order->status->value }}</span>
                <span class="right">{{ Number::currency($order->totalCents() / 100) }}</span>
                <small>{{ $order->items->pluck('name')->join(', ') }}</small>
            </div>
        @empty
            <p class="muted">No orders yet.</p>
        @endforelse
    </aside>
</div>
