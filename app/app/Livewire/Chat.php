<?php

namespace App\Livewire;

use App\Assistant\Assistant;
use App\Enums\MessageStatus;
use App\Jobs\AnswerMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Layout('layouts.app')]
class Chat extends Component
{
    #[Validate('required|string|max:2000')]
    public string $text = '';

    public function send(Assistant $assistant): void
    {
        $this->text = trim($this->text);
        $this->validate();

        if (! RateLimiter::attempt('chat:'.auth()->id(), config('assistant.max_messages_per_minute'), fn () => true)) {
            $this->addError('text', 'Too many messages. Please wait a minute.');

            return;
        }

        $conversation = $this->conversation() ?? $this->user()->conversations()->create();
        try {
            DB::transaction(function () use ($assistant, $conversation) {
                AnswerMessage::dispatch($assistant->ask($conversation, $this->text)->id);
            });
        } catch (UniqueConstraintViolationException) {
            $this->addError('text', 'Please wait for the answer to your last message.');

            return;
        }
        $this->reset('text');
    }

    public function startOver(): void
    {
        if ($this->conversation()?->messages()->exists()) {
            $this->user()->conversations()->create();
        }
    }

    public function render(): View
    {
        $conversation = $this->conversation()?->load(['messages.toolCalls', 'refunds.order']);

        return view('livewire.chat', [
            'conversation' => $conversation,
            'messages' => $conversation->messages ?? collect(),
            'waiting' => (bool) $conversation?->messages->contains('status', MessageStatus::Working),
            'orders' => $this->user()->orders()->with(['items', 'refunds'])->latest('placed_at')->get(),
        ]);
    }

    private function conversation(): ?Conversation
    {
        return $this->user()->conversations()->latest('id')->first();
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
