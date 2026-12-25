<?php

namespace Tests\Feature;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Assistant\ClaudeClient;
use App\Assistant\Toolbox;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class ClaudeClientTest extends TestCase
{
    private array $sent;

    private function client(Response $response): ClaudeClient
    {
        return new ClaudeClient(new Client(apiKey: 'test', requestOptions: RequestOptions::with(
            maxRetries: 0,
            middleware: [function (RequestInterface $request) use ($response) {
                $this->sent = json_decode((string) $request->getBody(), true);

                return $response;
            }],
        )), 'claude-opus-5-6', 'low');
    }

    public function test_the_request_and_the_reply(): void
    {
        $content = [
            ['type' => 'thinking', 'signature' => 'abc', 'thinking' => ''],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'input' => ['limit' => 5], 'name' => 'list_orders'],
        ];
        $passage = [
            'type' => 'search_result', 'source' => '/help/warranty', 'title' => 'Warranty',
            'content' => [['type' => 'text', 'text' => 'Grinders: 3 years.']], 'citations' => ['enabled' => true],
        ];
        $history = [
            ['role' => 'user', 'content' => 'Is it covered?'],
            ['role' => 'assistant', 'content' => $content],
            ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => [$passage], 'is_error' => false],
            ]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Yes.', 'citations' => [[
                'type' => 'search_result_location', 'source' => '/help/warranty', 'title' => 'Warranty', 'cited_text' => 'Grinders: 3 years.',
                'search_result_index' => 0, 'start_block_index' => 0, 'end_block_index' => 1,
            ]]]]],
            ['role' => 'user', 'content' => 'Thanks'],
        ];
        $reply = $this->client(new Response(200, ['content-type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6',
            'content' => $content, 'stop_reason' => 'tool_use', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 2, 'cache_read_input_tokens' => 3, 'cache_creation_input_tokens' => 4],
        ])))->send('Be nice.', app(Toolbox::class)->definitions(), $history);

        $this->assertSame(['claude-opus-5-6', 3000], [$this->sent['model'], $this->sent['max_tokens']]);
        $this->assertSame('Be nice.', $this->sent['system']);
        $this->assertEquals($history, $this->sent['messages']);
        $this->assertSame(['type' => 'ephemeral'], $this->sent['cache_control']);
        $this->assertSame(['effort' => 'low'], $this->sent['output_config']);
        $this->assertTrue($this->sent['tools'][0]['strict']);
        $this->assertSame('tool_use', $reply->stopReason);
        $this->assertEquals($content, $reply->content);
        $this->assertSame([1, 2, 3, 4], [$reply->inputTokens, $reply->outputTokens, $reply->cacheReadTokens, $reply->cacheWriteTokens]);
    }
}
