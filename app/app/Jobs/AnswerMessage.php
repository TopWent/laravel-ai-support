<?php

namespace App\Jobs;

use App\Assistant\Assistant;
use App\Assistant\ModelClient;
use App\Enums\MessageStatus;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

#[Tries(1)]
#[Timeout(180)]
#[FailOnTimeout]
class AnswerMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $messageId) {}

    public function handle(Assistant $assistant, ModelClient $model): void
    {
        $reply = Message::findOrFail($this->messageId);
        if ($reply->status === MessageStatus::Working) {
            $assistant->answer($reply, $model);
        }
    }

    public function failed(): void
    {
        $reply = Message::find($this->messageId);
        if ($reply?->status === MessageStatus::Working) {
            $reply->giveUp('Technical error.');
        }
    }
}
