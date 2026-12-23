<?php

namespace App\Assistant;

use App\Models\Conversation;

interface Tool
{
    public function name(): string;

    public function description(): string;

    public function properties(): array;

    public function rules(): array;

    public function run(Conversation $conversation, array $input): ToolResult;
}
