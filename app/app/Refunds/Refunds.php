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

    public function request(
        User $customer,
        string $orderNumber,
        array $quantities,
        RefundReason $reason,
        ?Conversation $conversation = null,
    ): Refund {
        return DB::transaction(function () use ($customer, $orderNumber, $quantities, $reason, $conversation) {
            $order = $customer->orders()->where('number', $orderNumber)->lockForUpdate()->first();
            if ($order === null) {
                throw new RefundRefused("There is no order {$orderNumber} on this account.");
            }
            $this->checkWindow($order);

            $taken = RefundItem::query()
                ->whereHas('refund', fn ($q) => $q->where('order_id', $order->id)->where('status', '!=', RefundStatus::Rejected))
                ->groupBy('order_item_id')
                ->selectRaw('order_item_id, sum(quantity) as quantity')
                ->pluck('quantity', 'order_item_id');

            $amount = 0;
            $lines = [];
            foreach ($quantities as $sku => $quantity) {
                $item = $order->items->firstWhere('sku', $sku)
                    ?? throw new RefundRefused("Order {$orderNumber} has no item {$sku}.");
                $left = $item->quantity - (int) ($taken[$item->id] ?? 0);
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
        $this->decide($staff, $refund, RefundStatus::Approved);
    }

    public function reject(User $staff, Refund $refund): void
    {
        $this->decide($staff, $refund, RefundStatus::Rejected);
    }

    private function decide(User $staff, Refund $refund, RefundStatus $decision): void
    {
        Gate::forUser($staff)->authorize('decide', $refund);

        DB::transaction(function () use ($staff, $refund, $decision) {
            $changed = Refund::whereKey($refund->id)
                ->where('status', RefundStatus::Pending)
                ->update(['status' => $decision, 'decided_by' => $staff->id, 'decided_at' => now()]);
            if ($changed === 0) {
                throw new RefundRefused('Someone has already decided on this refund.');
            }
            AuditEntry::record($staff, "refund.{$decision->value}", $refund);

            // The jobs table is in this database, so an approval is never saved without its payment job.
            if ($decision === RefundStatus::Approved) {
                SendRefund::dispatch($refund->id);
            }
        });
        $refund->refresh();
    }

    private function checkWindow(Order $order): void
    {
        if ($order->status !== OrderStatus::Delivered || $order->delivered_at === null) {
            throw new RefundRefused("Order {$order->number} has not been delivered yet, so it cannot be refunded here.");
        }
        if ($order->delivered_at->addDays(self::WINDOW_DAYS)->isPast()) {
            throw new RefundRefused(
                "Order {$order->number} was delivered more than ".self::WINDOW_DAYS.' days ago, so it is past the refund window.'
            );
        }
    }
}
