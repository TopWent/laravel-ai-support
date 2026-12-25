<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class ToolCall extends Model
{
    public const UPDATED_AT = null;

    protected $casts = ['input' => 'array', 'output' => 'array', 'is_error' => 'boolean'];
}
