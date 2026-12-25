<?php

namespace App\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Approved = 'approved';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Rejected => 'Declined',
            self::Approved => 'Approved, being paid',
            self::Completed => 'Paid',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending, self::Approved => 'yellow',
            self::Rejected => 'red',
            self::Completed => 'green',
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Rejected || $this === self::Completed;
    }
}
