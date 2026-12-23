<?php

namespace App\Jobs;

use App\Assistant\Assistant;
use App\Enums\MessageStatus;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class AnswerMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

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
