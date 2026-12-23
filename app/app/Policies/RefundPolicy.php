<?php

namespace App\Policies;

use App\Models\Refund;
use App\Models\User;

class RefundPolicy
{
    public function decide(User $user, Refund $refund): bool
    {
        return $user->isStaff() && $refund->order->user_id !== $user->id;
    }
}
