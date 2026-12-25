<?php

namespace App\Http\Controllers;

use App\Enums\MessageStatus;
use App\Models\AuditEntry;
use App\Models\Conversation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ConversationController
{
    public function index(): View
    {
        return view('conversations', [
            'conversations' => Conversation::with('user')
                ->withSum('modelRequests as cost_microusd', 'cost_microusd')
                ->orderBy('handed_off_at')->latest('id')->simplePaginate(30),
        ]);
    }

    public function show(Conversation $conversation): View
    {
        return view('conversation', [
            'openedAt' => now()->timestamp,
            'conversation' => $conversation->load(['user', 'messages.toolCalls', 'messages.modelRequests', 'modelRequests']),
        ]);
    }

    public function markAnswered(Request $request, Conversation $conversation): RedirectResponse
    {
        $openedAt = Date::createFromTimestamp($request->integer('opened_at'));

        DB::transaction(function () use ($request, $conversation, $openedAt) {
            $closed = Conversation::whereKey($conversation->id)
                ->whereNotNull('handed_off_at')
                ->whereDoesntHave('messages', fn ($query) => $query
                    ->where('updated_at', '>=', $openedAt)
                    ->orWhere('status', MessageStatus::Working))
                ->update(['handed_off_at' => null, 'hand_off_reason' => null]);
            if ($closed === 1) {
                AuditEntry::record($request->user(), 'conversation.answered', $conversation, [
                    'reason' => $conversation->hand_off_reason,
                ]);
            }
        });

        return back();
    }
}
