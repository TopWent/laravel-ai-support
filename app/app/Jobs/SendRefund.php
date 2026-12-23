<?php

namespace App\Jobs;

use App\Enums\RefundStatus;
use App\Models\AuditEntry;
use App\Models\Refund;
use App\Refunds\PaymentGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class SendRefund implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public function __construct(public int $refundId) {}

    public function backoff(): array
    {
        return [5, 30, 120, 600, 3600];
    }

    public function handle(PaymentGateway $gateway): void
    {
        $refund = Refund::with('order')->findOrFail($this->refundId);
        if ($refund->status !== RefundStatus::Approved) {
            return;
        }

        $reference = $gateway->refund($refund->idempotency_key, $refund->order->number, $refund->amount_cents);

        DB::transaction(function () use ($refund, $reference) {
            $changed = Refund::whereKey($refund->id)
                ->where('status', RefundStatus::Approved)
                ->update(['status' => RefundStatus::Completed, 'provider_reference' => $reference]);
            if ($changed === 1) {
                AuditEntry::record(null, 'refund.completed', $refund, ['reference' => $reference]);
            }
        });
    }
}
