<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolResult;
use App\Models\Conversation;
use App\Models\Order;

class ListOrders implements Tool
{
    public function name(): string
    {
        return 'list_orders';
    }

    public function description(): string
    {
        return "List the customer's own most recent orders, newest first. "
            .'Use it when they mention an order without its number.';
    }

    public function properties(): array
    {
        return ['limit' => ['type' => 'integer', 'description' => 'How many orders, 1 to 10.']];
    }

    public function rules(): array
    {
        return ['limit' => ['required', 'integer', 'between:1,10']];
    }

    public function run(Conversation $conversation, array $input): ToolResult
    {
        $orders = $conversation->user->orders()->with('items')->latest('placed_at')->limit($input['limit'])->get();
        $timezone = config('app.shop_timezone');

        return ToolResult::data([
            'today' => today($timezone)->toDateString(),
            'orders' => $orders->map(fn (Order $order) => [
                'number' => $order->number,
                'status' => $order->status->value,
                'placed_on' => $order->placed_at->timezone($timezone)->toDateString(),
                'total_usd' => $order->totalCents() / 100,
                'items' => $order->items->pluck('name')->all(),
            ])->all(),
        ]);
    }
}
