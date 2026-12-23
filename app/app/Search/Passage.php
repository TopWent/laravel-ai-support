<?php

namespace App\Search;

final readonly class Passage
{
    public function __construct(
        public string $slug,
        public string $title,
        public string $heading,
        public string $content,
        public float $similarity,
    ) {}
}
