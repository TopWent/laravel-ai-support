<?php

namespace App\Livewire;

use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Models\User;
use App\Refunds\RefundRefused;
use App\Refunds\Refunds;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Refund requests')]
class RefundQueue extends Component
{
    public function decide(Refunds $refunds, int $id, bool $approve): void
    {
        /** @var User $staff */
        $staff = auth()->user();
        $refund = Refund::findOrFail($id);

        try {
            $approve ? $refunds->approve($staff, $refund) : $refunds->reject($staff, $refund);
        } catch (RefundRefused $e) {
            Flux::toast($e->getMessage(), variant: 'danger');
        }
    }

    public function render(): View
    {
        $refunds = Refund::with(['order.user', 'items.orderItem']);

        return view('livewire.refund-queue', [
            'pending' => (clone $refunds)
                ->whereIn('status', RefundStatus::NEEDS_STAFF)
                ->oldest()
                ->oldest('id')
                ->limit(50)
                ->get(),
            'decided' => (clone $refunds)
                ->whereNotIn('status', RefundStatus::NEEDS_STAFF)
                ->latest('decided_at')
                ->limit(20)
                ->get(),
        ]);
    }
}
