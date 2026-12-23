<?php

namespace App\Assistant;

class DemoModel implements ModelClient
{
    public function send(string $instructions, array $tools, array $turns): ModelReply
    {
        $last = end($turns)['content'] ?? '';
        if (is_string($last)) {
            return $this->firstStep($last);
        }

        $question = '';
        foreach ($turns as $turn) {
            if ($turn['role'] === 'user' && is_string($turn['content'])) {
                $question = $turn['content'];
            }
        }

        return $this->nextStep($question, $last[0]);
    }

    private function firstStep(string $question): ModelReply
    {
        return match (true) {
            preg_match('/\bNB-\d+/i', $question, $m) === 1 => $this->call('get_order', ['order_number' => $m[0]]),
            preg_match('/\b(human|person|agent)\b/i', $question) === 1 => $this->call('hand_off', ['reason' => 'The customer asked for a person.']),
            preg_match('/\bmy (last |recent )?orders?\b/i', $question) === 1 => $this->call('list_orders', ['limit' => 5]),
            default => $this->call('search_help', ['query' => mb_substr($question, 0, 500)]),
        };
    }

    private function nextStep(string $question, array $result): ModelReply
    {
        $block = $result['content'][0];
        if ($block['type'] === 'search_result') {
            $text = $block['content'][0]['text'];

            return $this->say(trim(substr($text, (int) strpos($text, "\n"))), [[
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
            isset($data['items']) && preg_match('/refund|money back/i', $question) === 1 => $this->call('request_refund', [
                'order_number' => $data['number'],
                'items' => array_map(fn (array $i) => ['sku' => $i['sku'], 'quantity' => $i['quantity']], $data['items']),
                'reason' => preg_match('/broken|damaged|crack/i', $question) === 1 ? 'damaged' : 'changed_mind',
            ]),
            isset($data['items']) => $this->say("Order {$data['number']} is {$data['status']}."
                .($data['tracking_number'] ? " The tracking number is {$data['tracking_number']}." : '')),
            isset($data['orders']) => $this->say("Your recent orders:\n".implode("\n", array_map(
                fn (array $o) => "{$o['number']}: {$o['status']}, \${$o['total_usd']}",
                $data['orders'],
            ))),
            isset($data['amount_usd']) => $this->say("I have sent a refund request for \${$data['amount_usd']}. A person on our team will review it."),
            isset($data['result']) => $this->say("I don't know, and the help centre doesn't say. Would you like me to pass this to a person?"),
            default => $this->say($data['status'] ?? 'Done.'),
        };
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
