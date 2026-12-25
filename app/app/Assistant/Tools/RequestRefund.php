<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolResult;
use App\Enums\RefundReason;
use App\Models\Conversation;
use App\Refunds\Refunds;
use Illuminate\Validation\Rule;

class RequestRefund implements Tool
{
    public function __construct(private Refunds $refunds) {}

    public function name(): string
    {
        return 'request_refund';
    }

    public function description(): string
    {
        return 'Ask the support team to refund items of a delivered order. A person reviews every request; '
            .'this does not pay anything. Get the order first to know the SKUs, and call this only after '
            .'the customer has clearly asked for a refund and said which items and why. '
            .'The shop calculates the amount.';
    }

    public function properties(): array
    {
        return [
            'order_number' => ['type' => 'string'],
            'items' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string'], 'quantity' => ['type' => 'integer']],
                    'required' => ['sku', 'quantity'],
                    'additionalProperties' => false,
                ],
            ],
            'reason' => ['type' => 'string', 'enum' => array_column(RefundReason::cases(), 'value')],
        ];
    }

    public function rules(): array
    {
        return [
            'order_number' => ['required', 'string', 'max:20'],
            'items' => ['required', 'array', 'max:50'],
            'items.*.sku' => ['required', 'string', 'distinct:strict'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', Rule::enum(RefundReason::class)],
        ];
    }

    public function run(Conversation $conversation, array $input): ToolResult
    {
        $refund = $this->refunds->request(
            customer: $conversation->user,
            orderNumber: strtoupper($input['order_number']),
            quantities: array_column($input['items'], 'quantity', 'sku'),
            reason: RefundReason::from($input['reason']),
            conversation: $conversation,
        );

        return ToolResult::data([
            'status' => 'waiting for a person to review it',
            'amount_usd' => $refund->amount_cents / 100,
        ]);
    }
}
