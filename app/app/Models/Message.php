<?php

namespace App\Models;

use App\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Ai\Responses\Data\FinishReason;

/** @property Conversation $conversation */
#[Unguarded]
class Message extends Model
{
    private const HANDED_OFF = "I couldn't finish this, so I passed it to our support team. They will reply by email within one business day.";

    protected $attributes = ['segments' => '[]'];

    protected $casts = ['status' => MessageStatus::class, 'segments' => 'array'];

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

    /** @return HasMany<ModelRequest, $this> */
    public function modelRequests(): HasMany
    {
        return $this->hasMany(ModelRequest::class)->orderBy('id');
    }

    public function wasRefused(): bool
    {
        return $this->modelRequests->contains('stop_reason', FinishReason::ContentFilter->value);
    }

    public function giveUp(string $reason): void
    {
        $this->conversation->handOff($reason);
        $this->update(['status' => MessageStatus::Failed, 'segments' => [['text' => self::HANDED_OFF, 'sources' => []]]]);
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
