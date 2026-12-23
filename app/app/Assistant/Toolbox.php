<?php

namespace App\Assistant;

use App\Models\Conversation;
use App\Refunds\RefundRefused;
use Illuminate\Support\Facades\Validator;
use Throwable;

class Toolbox
{
    private array $tools = [];

    public function __construct(iterable $tools)
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function definitions(): array
    {
        return array_values(array_map(fn (Tool $tool) => [
            'name' => $tool->name(),
            'description' => $tool->description(),
            'strict' => true,
            'input_schema' => [
                'type' => 'object',
                'properties' => $tool->properties(),
                'required' => array_keys($tool->properties()),
                'additionalProperties' => false,
            ],
        ], $this->tools));
    }

    public function run(string $name, Conversation $conversation, array $input): ToolResult
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return ToolResult::error("There is no tool {$name}.");
        }

        $validator = Validator::make($input, $tool->rules());
        if ($validator->fails()) {
            return ToolResult::error('Invalid input: '.implode(' ', $validator->errors()->all()));
        }

        try {
            return $tool->run($conversation, $validator->validated());
        } catch (RefundRefused $e) {
            return ToolResult::error($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return ToolResult::error('This is temporarily unavailable.');
        }
    }
}
