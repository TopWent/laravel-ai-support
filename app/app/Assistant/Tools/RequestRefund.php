<?php

namespace App\Assistant\Tools;

use App\Enums\RefundReason;
use App\Models\Conversation;
use App\Models\Message;
use App\Refunds\Refunds;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Ai\Tools\Request;

class RequestRefund extends SupportTool
{
    public function __construct(Message $reply, private Refunds $refunds)
    {
        parent::__construct($reply);
    }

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

    public function schema(JsonSchema $schema): array
    {
        return [
            'order_number' => $schema->string()->required(),
            'items' => $schema->array()->items($schema->object([
                'sku' => $schema->string()->required(),
                'quantity' => $schema->integer()->required(),
            ]))->required(),
            'reason' => $schema->string()->enum(RefundReason::class)->required(),
        ];
    }

    protected function rules(): array
    {
        return [
            'order_number' => ['required', 'string', 'max:20'],
            'items' => ['required', 'array', 'max:50'],
            'items.*.sku' => ['required', 'string', 'distinct:strict'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', Rule::enum(RefundReason::class)],
        ];
    }

    protected function runAndRecord(Request $request): array
    {
        // Without a record of the call the model would be told that it failed, and could try again.
        return DB::transaction(fn () => parent::runAndRecord($request));
    }

    protected function run(Conversation $conversation, array $input): array
    {
        $refund = $this->refunds->request(
            customer: $conversation->user,
            orderNumber: strtoupper($input['order_number']),
            quantities: array_map(intval(...), array_column($input['items'], 'quantity', 'sku')),
            reason: RefundReason::from($input['reason']),
            conversation: $conversation,
        );

        return [
            'status' => 'waiting for a person to review it',
            'amount_usd' => $refund->amount_cents / 100,
        ];
    }
}
