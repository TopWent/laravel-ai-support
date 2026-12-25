<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use Illuminate\View\View;

class ConversationController
{
    public function index(): View
    {
        return view('conversations', [
            'conversations' => Conversation::with('user')
                ->withSum('modelRequests as cost_microusd', 'cost_microusd')
                ->latest('id')->simplePaginate(30),
        ]);
    }

    public function show(Conversation $conversation): View
    {
        return view('conversation', [
            'conversation' => $conversation->load(['user', 'messages.toolCalls', 'modelRequests']),
        ]);
    }
}
