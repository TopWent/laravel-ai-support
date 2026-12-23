<?php

namespace App\Enums;

enum MessageStatus: string
{
    case Working = 'working';
    case Done = 'done';
    case Failed = 'failed';
}
