<x-layouts::app title="Conversations">
    <flux:card class="space-y-4">
        <flux:heading size="lg" level="1">Conversations</flux:heading>
        <flux:table>
            <flux:table.columns>
                <flux:table.column>#</flux:table.column>
                <flux:table.column>Customer</flux:table.column>
                <flux:table.column>Started</flux:table.column>
                <flux:table.column>Needs a person</flux:table.column>
                <flux:table.column align="end">Cost</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($conversations as $conversation)
                    <flux:table.row>
                        <flux:table.cell>
                            <flux:link :href="route('conversations.show', $conversation)">{{ $conversation->id }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell variant="strong">{{ $conversation->user->name }}</flux:table.cell>
                        <flux:table.cell>{{ $conversation->created_at->diffForHumans() }}</flux:table.cell>
                        <flux:table.cell class="min-w-64 whitespace-normal">{{ $conversation->hand_off_reason }}</flux:table.cell>
                        <flux:table.cell align="end">${{ number_format($conversation->cost_microusd / 1_000_000, 4) }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5">No conversations yet.</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
        {{ $conversations->links() }}
    </flux:card>
</x-layouts::app>
