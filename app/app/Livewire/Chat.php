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
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Support')]
class Chat extends Component
{
    #[Locked]
    public ?int $conversationId = null;

    #[Validate('required|string|max:2000', onUpdate: false)]
    public string $text = '';

    public function mount(): void
    {
        $this->conversationId = $this->user()->conversations()->latest('id')->value('id');
    }

    public function send(Assistant $assistant): void
    {
        $this->text = Str::trim($this->text);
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
        $this->conversationId = $conversation->id;
        $this->reset('text');
    }

    public function startOver(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function render(): View
    {
        $conversation = $this->conversation()?->load([
            'messages:id,conversation_id,role,status,segments',
            'messages.toolCalls:id,message_id,name',
            'refunds.order',
        ]);

        return view('livewire.chat', [
            'conversation' => $conversation,
            'messages' => $conversation->messages ?? collect(),
            'waiting' => (bool) $conversation?->messages->contains('status', MessageStatus::Working),
            'orders' => $this->user()->orders()->with('items')->latest('placed_at')->limit(10)->get(),
        ]);
    }

    private function conversation(): ?Conversation
    {
        return $this->user()->conversations()->find($this->conversationId);
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
