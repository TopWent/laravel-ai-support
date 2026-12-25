<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolResult;
use App\Models\Conversation;

class HandOff implements Tool
{
    public function name(): string
    {
        return 'hand_off';
    }

    public function description(): string
    {
        return 'Pass the conversation to a person on the support team. Use it when the customer asks for a person, '
            .'or when neither the help center nor the other tools can solve their problem.';
    }

    public function properties(): array
    {
        return ['reason' => ['type' => 'string', 'description' => 'What the customer needs, in one sentence.']];
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    public function run(Conversation $conversation, array $input): ToolResult
    {
        $conversation->handOff($input['reason']);

        return ToolResult::data(['status' => 'The support team will reply by email within one business day.']);
    }
}
