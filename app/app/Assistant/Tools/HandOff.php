<?php

namespace App\Assistant\Tools;

use App\Models\Conversation;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class HandOff extends SupportTool
{
    public function name(): string
    {
        return 'hand_off';
    }

    public function description(): string
    {
        return 'Pass the conversation to a person on the support team, who will reply by email.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['reason' => $schema->string()->description('What the customer needs, in one sentence.')->required()];
    }

    protected function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    protected function run(Conversation $conversation, array $input): array
    {
        $conversation->handOff($input['reason']);

        return ['status' => 'The support team will reply by email within one business day.'];
    }
}
