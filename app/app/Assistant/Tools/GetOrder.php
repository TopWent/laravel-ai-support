<?php

namespace App\Assistant\Tools;

use App\Models\Conversation;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\RefundItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class GetOrder extends SupportTool
{
    public function name(): string
    {
        return 'get_order';
    }

    public function description(): string
    {
        return "Get one of the customer's own orders: status, dates, tracking number, items with their SKUs, and refunds.";
    }

    public function schema(JsonSchema $schema): array
    {
        return ['order_number' => $schema->string()->description('For example NB-1001.')->required()];
    }

    protected function rules(): array
    {
        return ['order_number' => ['required', 'string', 'max:20']];
    }

    protected function run(Conversation $conversation, array $input): array
    {
        $order = $conversation->user->orders()
            ->with(['items', 'refunds.items.orderItem'])
            ->where('number', strtoupper($input['order_number']))
            ->first();
        if ($order === null) {
            return ['error' => "There is no order {$input['order_number']} on this account."];
        }

        $timezone = config('app.shop_timezone');

        return [
            'today' => today($timezone)->toDateString(),
            'number' => $order->number,
            'status' => $order->status->value,
            'placed_on' => $order->placed_at->timezone($timezone)->toDateString(),
            'delivered_on' => $order->delivered_at?->timezone($timezone)->toDateString(),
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
                'items' => $refund->items->map(fn (RefundItem $item) => [
                    'sku' => $item->orderItem->sku,
                    'quantity' => $item->quantity,
                ])->all(),
            ])->all(),
        ];
    }
}
