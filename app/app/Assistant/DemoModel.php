<?php

namespace App\Assistant;

use Illuminate\Support\Str;

class DemoModel implements ModelClient
{
    public function send(string $instructions, array $tools, array $turns): ModelReply
    {
        $last = end($turns)['content'] ?? '';
        if (is_string($last)) {
            $before = (string) json_encode(array_slice($turns, -2, 1));

            return $this->firstStep($last, offered: str_contains($before, 'pass this to a person'));
        }

        $question = '';
        foreach ($turns as $turn) {
            if ($turn['role'] === 'user' && is_string($turn['content'])) {
                $question = $turn['content'];
            }
        }

        return $this->nextStep($question, $last[0]);
    }

    private function firstStep(string $question, bool $offered): ModelReply
    {
        $order = Str::match('/\bNB-\d+/i', $question);
        $wantsPerson = Str::isMatch('/\b(human|person|agent)\b/i', $question)
            || ($offered && Str::isMatch('/^(yes|sure|ok)\b/i', $question));

        return match (true) {
            $order !== '' => $this->call('get_order', ['order_number' => $order]),
            $wantsPerson => $this->call('hand_off', ['reason' => 'The customer asked for a person.']),
            Str::isMatch('/\bmy (last |recent )?orders?\b/i', $question) => $this->call('list_orders', ['limit' => 5]),
            default => $this->call('search_help', ['query' => Str::substr($question, 0, 500)]),
        };
    }

    private function nextStep(string $question, array $result): ModelReply
    {
        $block = $result['content'][0];
        if ($block['type'] === 'search_result') {
            $text = $block['content'][0]['text'];

            return $this->say(trim(Str::after($text, "\n")), [[
                'type' => 'search_result_location',
                'cited_text' => $text,
                'source' => $block['source'],
                'title' => $block['title'],
                'search_result_index' => 0,
                'start_block_index' => 0,
                'end_block_index' => 1,
            ]]);
        }
        if ($result['is_error']) {
            return $this->say($block['text']);
        }

        $data = json_decode($block['text'], true);

        return match (true) {
            isset($data['items']) && $this->wantsRefund($question) => $this->call('request_refund', [
                'order_number' => $data['number'],
                'items' => array_map(
                    fn (array $item) => ['sku' => $item['sku'], 'quantity' => $item['quantity']],
                    $this->named($question, $data['items']),
                ),
                'reason' => Str::isMatch('/broken|damaged|crack|bent/i', $question) ? 'damaged' : 'changed_mind',
            ]),
            isset($data['items']) => $this->say("Order {$data['number']} is {$data['status']}."
                .($data['tracking_number'] ? " The tracking number is {$data['tracking_number']}." : '')),
            ($data['orders'] ?? null) === [] => $this->say('You have no orders yet.'),
            isset($data['orders']) => $this->say("Your recent orders:\n".implode("\n", array_map(
                fn (array $o) => "{$o['number']}: {$o['status']}, \${$o['total_usd']}",
                $data['orders'],
            ))),
            isset($data['amount_usd']) => $this->say(
                "I have sent a refund request for \${$data['amount_usd']}. A person on our team will review it."
            ),
            isset($data['result']) => $this->say(
                "I don't know, and the help center doesn't say. Would you like me to pass this to a person?"
            ),
            default => $this->say($data['status'] ?? 'Done.'),
        };
    }

    private function wantsRefund(string $question): bool
    {
        return Str::isMatch('/(refund|money back)[^?]*$/i', $question)
            && ! Str::isMatch("/(not|n[’']?t) want (a|the|any) refund/iu", $question);
    }

    private function named(string $question, array $items): array
    {
        $named = array_filter(
            $items,
            fn (array $item) => Str::contains($question, Str::matchAll('/[a-z]{4,}/i', $item['name']), ignoreCase: true),
        );

        return array_values($named ?: $items);
    }

    private function call(string $tool, array $input): ModelReply
    {
        return new ModelReply('demo-rules', 'tool_use', [
            ['type' => 'tool_use', 'id' => 'demo_'.bin2hex(random_bytes(6)), 'name' => $tool, 'input' => $input],
        ]);
    }

    private function say(string $text, array $citations = []): ModelReply
    {
        return new ModelReply('demo-rules', 'end_turn', [['type' => 'text', 'text' => $text, 'citations' => $citations]]);
    }
}
