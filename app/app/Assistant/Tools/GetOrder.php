<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolResult;
use App\Models\Conversation;
use App\Models\OrderItem;
use App\Models\Refund;

class GetOrder implements Tool
{
    public function name(): string
    {
        return 'get_order';
    }

    public function description(): string
    {
        return "Get one of the customer's own orders: status, dates, tracking number, items with their SKUs, and refunds.";
    }

    public function properties(): array
    {
        return ['order_number' => ['type' => 'string', 'description' => 'For example NB-1001.']];
    }

    public function rules(): array
    {
        return ['order_number' => ['required', 'string', 'max:20']];
    }

    public function run(Conversation $conversation, array $input): ToolResult
    {
        $order = $conversation->user->orders()
            ->with(['items', 'refunds'])
            ->where('number', strtoupper($input['order_number']))
            ->first();
        if ($order === null) {
            return ToolResult::error("There is no order {$input['order_number']} on this account.");
        }

        return ToolResult::data([
            'number' => $order->number,
            'status' => $order->status->value,
            'placed_on' => $order->placed_at->toDateString(),
            'delivered_on' => $order->delivered_at?->toDateString(),
            'tracking_number' => $order->tracking_number,
            'total_usd' => $order->totalCents() / 100,
            'customer_note' => $order->customer_note,
            'items' => $order->items->map(fn (OrderItem $item) => [
                'sku' => $item->sku,
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price_usd' => $item->unit_price_cents / 100,
            ])->all(),
            'refunds' => $order->refunds->map(fn (Refund $refund) => [
                'status' => $refund->status->value,
                'amount_usd' => $refund->amount_cents / 100,
            ])->all(),
        ]);
    }
}
