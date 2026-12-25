<?php

namespace App\Refunds;

use App\Enums\OrderStatus;
use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Jobs\SendRefund;
use App\Models\AuditEntry;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Refund;
use App\Models\RefundItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class Refunds
{
    public const WINDOW_DAYS = 30;

    public const RETURN_LABEL_CENTS = 800;

    public function request(
        User $customer,
        string $orderNumber,
        array $quantities,
        RefundReason $reason,
        ?Conversation $conversation = null,
    ): Refund {
        return DB::transaction(function () use ($customer, $orderNumber, $quantities, $reason, $conversation) {
            $order = $customer->orders()->where('number', $orderNumber)->lockForUpdate()->first()
                ?? throw new RefundRefused("There is no order {$orderNumber} on this account.");
            $this->checkWindow($order);

            $items = $order->items->keyBy('sku');
            $requested = $this->requestedQuantities($order);
            $amount = 0;
            $lines = [];
            foreach ($quantities as $sku => $quantity) {
                $item = $items->get($sku)
                    ?? throw new RefundRefused("Order {$orderNumber} has no item {$sku}.");
                $left = $item->quantity - ($requested[$item->id] ?? 0);
                if ($quantity < 1 || $quantity > $left) {
                    throw new RefundRefused($left > 0
                        ? "Only {$left} of {$item->name} can still be refunded."
                        : "A refund for {$item->name} was already requested.");
                }
                $amount += $quantity * $item->unit_price_cents;
                $lines[] = ['order_item_id' => $item->id, 'quantity' => $quantity];
            }
            if ($lines === []) {
                throw new RefundRefused('Choose at least one item to refund.');
            }
            if ($reason === RefundReason::ChangedMind) {
                $amount -= self::RETURN_LABEL_CENTS;
            }
            if ($amount <= 0) {
                throw new RefundRefused('Nothing is left to refund after the return label fee.');
            }

            $refund = Refund::create([
                'idempotency_key' => (string) Str::uuid(),
                'order_id' => $order->id,
                'conversation_id' => $conversation?->id,
                'status' => RefundStatus::Pending,
                'reason' => $reason,
                'amount_cents' => $amount,
            ]);
            $refund->items()->createMany($lines);
            AuditEntry::record($customer, 'refund.requested', $refund, [
                'amount_cents' => $amount,
                'via_assistant' => $conversation !== null,
            ]);

            return $refund;
        });
    }

    public function approve(User $staff, Refund $refund): void
    {
        $this->decide($staff, $refund, RefundStatus::Approved, RefundStatus::NEEDS_STAFF);
    }

    public function reject(User $staff, Refund $refund): void
    {
        $this->decide($staff, $refund, RefundStatus::Rejected, [RefundStatus::Pending]);
    }

    private function decide(User $staff, Refund $refund, RefundStatus $decision, array $from): void
    {
        Gate::forUser($staff)->authorize('decide', $refund);

        DB::transaction(function () use ($staff, $refund, $decision, $from) {
            $changed = Refund::whereKey($refund->id)
                ->whereIn('status', $from)
                ->update(['status' => $decision, 'decided_by' => $staff->id, 'decided_at' => now()]);
            if ($changed === 0) {
                throw new RefundRefused('This refund has already been decided.');
            }
            AuditEntry::record($staff, "refund.{$decision->value}", $refund);

            if ($decision === RefundStatus::Approved) {
                SendRefund::dispatch($refund->id);
            }
        });
        $refund->refresh();
    }

    private function requestedQuantities(Order $order): array
    {
        return RefundItem::query()
            ->whereHas('refund', fn ($query) => $query->whereBelongsTo($order)->where('status', '!=', RefundStatus::Rejected))
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, sum(quantity) as quantity')
            ->pluck('quantity', 'order_item_id')
            ->all();
    }

    private function checkWindow(Order $order): void
    {
        if ($order->status !== OrderStatus::Delivered || $order->delivered_at === null) {
            throw new RefundRefused("Order {$order->number} has not been delivered yet, so it cannot be refunded here.");
        }
        $deliveredAt = $order->delivered_at->timezone(config('app.shop_timezone'));
        if ($deliveredAt->addDays(self::WINDOW_DAYS)->endOfDay()->isPast()) {
            throw new RefundRefused(
                "Order {$order->number} was delivered more than ".self::WINDOW_DAYS.' days ago, so it is past the refund window.'
            );
        }
    }
}
