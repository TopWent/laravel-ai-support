<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;

/** @property User $user */
#[Unguarded]
class Conversation extends Model
{
    protected $casts = ['handed_off_at' => 'immutable_datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }

    /** @return HasManyThrough<ModelRequest, Message, $this> */
    public function modelRequests(): HasManyThrough
    {
        return $this->hasManyThrough(ModelRequest::class, Message::class);
    }

    /** @return HasManyThrough<ToolCall, Message, $this> */
    public function toolCalls(): HasManyThrough
    {
        return $this->hasManyThrough(ToolCall::class, Message::class);
    }

    public function handOff(string $reason): void
    {
        DB::transaction(function () use ($reason) {
            $current = self::lockForUpdate()->findOrFail($this->id);
            $known = (string) $current->hand_off_reason;
            $current->update([
                'handed_off_at' => $current->handed_off_at ?? now(),
                'hand_off_reason' => str_contains($known, $reason) ? $known : trim("{$known} {$reason}"),
            ]);
        });
        $this->refresh();
    }
}
