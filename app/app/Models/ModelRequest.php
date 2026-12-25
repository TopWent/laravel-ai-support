<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class ModelRequest extends Model
{
    public const UPDATED_AT = null;

    protected $attributes = ['input_tokens' => 0, 'output_tokens' => 0, 'cost_microusd' => 0];

    /** @return BelongsTo<Message, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
