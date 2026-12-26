<?php

namespace App\Assistant\Tools;

use App\Models\Conversation;
use App\Models\Order;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class ListOrders extends SupportTool
{
    public function name(): string
    {
        return 'list_orders';
    }

    public function description(): string
    {
        return "List the customer's own 10 most recent orders, newest first. "
            .'Use it before you ask the customer for an order number.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function rules(): array
    {
        return [];
    }

    protected function run(Conversation $conversation, array $input): array
    {
        $orders = $conversation->user->orders()->with('items')->latest('placed_at')->limit(10)->get();
        $timezone = config('app.shop_timezone');

        return [
            'today' => today($timezone)->toDateString(),
            'orders' => $orders->map(fn (Order $order) => [
                'number' => $order->number,
                'status' => $order->status->value,
                'placed_on' => $order->placed_at->timezone($timezone)->toDateString(),
                'total_usd' => $order->totalCents() / 100,
                'items' => $order->items->pluck('name')->all(),
            ])->all(),
        ];
    }
}
