<?php

namespace App\Assistant;

final readonly class ToolResult
{
    private function __construct(public array $content, public bool $isError) {}

    public static function data(array $data): self
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return new self([['type' => 'text', 'text' => $json]], false);
    }

    public static function blocks(array $blocks): self
    {
        return new self($blocks, false);
    }

    public static function error(string $message): self
    {
        return new self([['type' => 'text', 'text' => $message]], true);
    }
}
