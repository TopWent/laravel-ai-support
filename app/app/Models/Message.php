<?php

namespace App\Models;

use App\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property Conversation $conversation */
#[Unguarded]
class Message extends Model
{
    private const HANDED_OFF = "I couldn't finish this, so I passed it to our support team. They will reply by email within one business day.";

    protected $attributes = ['segments' => '[]', 'turns' => '[]'];

    protected $casts = ['status' => MessageStatus::class, 'segments' => 'array', 'turns' => 'array'];

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return HasMany<ToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class)->orderBy('id');
    }

    public function giveUp(string $reason): void
    {
        $this->conversation->handOff($reason);
        $this->update([
            'status' => MessageStatus::Failed,
            'segments' => [['text' => self::HANDED_OFF, 'sources' => []]],
            'turns' => [...$this->turns, ['role' => 'assistant', 'content' => self::HANDED_OFF]],
        ]);
    }

    public function text(): string
    {
        return implode('', array_column($this->segments, 'text'));
    }

    public function sources(): array
    {
        return array_values(array_unique(array_merge(...array_column($this->segments, 'sources')), SORT_REGULAR));
    }
}
