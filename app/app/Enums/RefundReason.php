<?php

namespace App\Enums;

enum RefundReason: string
{
    case Damaged = 'damaged';
    case WrongItem = 'wrong_item';
    case NotAsDescribed = 'not_as_described';
    case ChangedMind = 'changed_mind';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
