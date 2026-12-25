<?php

namespace App\Jobs;

use App\Assistant\Assistant;
use App\Enums\MessageStatus;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Throwable;

#[Tries(1)]
#[Timeout(180)]
#[FailOnTimeout]
class AnswerMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $messageId) {}

    public function handle(Assistant $assistant): void
    {
        $assistant->answer(Message::findOrFail($this->messageId));
    }

    public function failed(?Throwable $e): void
    {
        $reply = Message::find($this->messageId);
        if ($reply?->status === MessageStatus::Working) {
            app(Assistant::class)->giveUp($reply, 'Technical error: '.($e?->getMessage() ?? 'unknown'));
        }
    }
}
