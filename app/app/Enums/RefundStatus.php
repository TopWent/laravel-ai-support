<?php

namespace App\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Approved = 'approved';
    case Completed = 'completed';
}
