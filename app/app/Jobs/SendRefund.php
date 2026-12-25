<?php

namespace App\Jobs;

use App\Enums\RefundStatus;
use App\Models\AuditEntry;
use App\Models\Refund;
use App\Refunds\PaymentGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;

#[Tries(8)]
#[Backoff(5, 30, 120, 600, 3600)]
class SendRefund implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $refundId) {}

    public function handle(PaymentGateway $gateway): void
    {
        $refund = Refund::with('order')->findOrFail($this->refundId);
        if ($refund->status !== RefundStatus::Approved) {
            return;
        }

        $reference = $gateway->refund($refund->idempotency_key, $refund->order->number, $refund->amount_cents);
        $this->finish($refund, RefundStatus::Completed, ['reference' => $reference]);
    }

    public function failed(): void
    {
        $this->finish(Refund::findOrFail($this->refundId), RefundStatus::PaymentFailed);
    }

    private function finish(Refund $refund, RefundStatus $status, array $data = []): void
    {
        DB::transaction(function () use ($refund, $status, $data) {
            $changed = Refund::whereKey($refund->id)
                ->where('status', RefundStatus::Approved)
                ->update(['status' => $status, 'provider_reference' => $data['reference'] ?? null]);
            if ($changed === 1) {
                AuditEntry::record(null, "refund.{$status->value}", $refund, $data);
            }
        });
    }
}
