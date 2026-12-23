<?php

namespace App\Assistant;

interface ModelClient
{
    public function send(string $instructions, array $tools, array $turns): ModelReply;
}
