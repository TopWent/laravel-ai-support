<?php

namespace Tests;

use App\Assistant\ModelClient;
use App\Assistant\ModelReply;
use RuntimeException;
use Throwable;

class ScriptedModel implements ModelClient
{
    public array $received = [];

    public array $setups = [];

    public function __construct(private array $steps) {}

    public function send(string $instructions, array $tools, array $turns): ModelReply
    {
        $this->received[] = $turns;
        $this->setups[] = [$instructions, $tools];
        $step = array_shift($this->steps) ?? throw new RuntimeException('The script is over.');
        if ($step instanceof ModelReply) {
            return $step;
        }
        if ($step instanceof Throwable) {
            throw $step;
        }
        if (is_string($step)) {
            return new ModelReply('claude-opus-5-6', $step, []);
        }
        $usesTool = in_array('tool_use', array_column($step, 'type'), true);

        return new ModelReply('claude-opus-5-6', $usesTool ? 'tool_use' : 'end_turn', $step, 1000, 100, 2000, 400);
    }

    public function lastToolOutput(): string
    {
        $turns = end($this->received);

        return json_encode(end($turns)['content'], JSON_UNESCAPED_SLASHES);
    }
}
