<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ToolCall extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['input' => 'array', 'output' => 'array', 'is_error' => 'boolean'];
}
