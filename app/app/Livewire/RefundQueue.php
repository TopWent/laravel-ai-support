<?php

namespace App\Livewire;

use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Models\User;
use App\Refunds\RefundRefused;
use App\Refunds\Refunds;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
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
            $this->addError('refund', $e->getMessage());
        }
    }

    public function render(): View
    {
        $refunds = Refund::with(['order.user', 'items.orderItem']);

        return view('livewire.refund-queue', [
            'pending' => (clone $refunds)->where('status', RefundStatus::Pending)->oldest()->get(),
            'decided' => (clone $refunds)->where('status', '!=', RefundStatus::Pending)->latest('decided_at')->limit(20)->get(),
        ]);
    }
}
