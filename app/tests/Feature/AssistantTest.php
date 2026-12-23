<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
use App\Assistant\ModelClient;
use App\Assistant\ModelReply;
use App\Assistant\Toolbox;
use App\Enums\MessageStatus;
use App\Jobs\AnswerMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModelRequest;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private function ask(string $text, ?Conversation $conversation = null): Message
    {
        $conversation ??= User::factory()->create()->conversations()->create();
        $reply = app(Assistant::class)->ask($conversation, $text);
        AnswerMessage::dispatchSync($reply->id);

        return $reply->refresh();
    }

    public function test_it_answers_from_an_article_and_links_it(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(1);
        $model = $this->scriptModel([
            [self::toolCall('search_help', ['query' => 'grinder warranty'])],
            [
                self::say('Your grinder is covered '),
                self::say('for 3 years') + ['citations' => [
                    ['type' => 'search_result_location', 'source' => '/help/warranty', 'title' => 'Warranty', 'cited_text' => '...'],
                ]],
                self::say('.'),
            ],
        ]);

        $reply = $this->ask('How long is the warranty?');

        $this->assertStringContainsString('"type":"search_result","source":"/help/warranty"', $model->lastToolOutput());
        $this->assertSame('Your grinder is covered for 3 years.', $reply->text());
        $this->assertSame([['title' => 'Warranty', 'url' => '/help/warranty']], $reply->sources());
    }

    public function test_the_model_is_told_when_nothing_was_found(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(2);
        $model = $this->scriptModel([[self::toolCall('search_help', ['query' => 'opening hours'])], [self::say("I don't know.")]]);

        $this->ask('When do you open?');

        $this->assertStringContainsString('Nothing in the help centre answers this.', $model->lastToolOutput());
        $this->assertStringNotContainsString('Grinders', $model->lastToolOutput());
    }

    public function test_the_next_turn_repeats_history_unchanged(): void
    {
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'abc'];
        $call = self::toolCall('list_orders', ['limit' => 3]);
        $model = $this->scriptModel([
            [$thinking, $call],
            [self::say('You have no orders.')],
            [self::say('You are welcome.')],
        ]);
        $first = $this->ask('My orders?');
        $this->ask('Thanks', $first->conversation);

        [, $second, $third] = $model->received;
        $this->assertSame($second, array_slice($third, 0, count($second)));
        $this->assertSame(json_encode([$thinking, $call]), json_encode($third[1]['content']));
        $this->assertSame('Thanks', end($third)['content']);
    }

    public function test_a_release_does_not_change_running_conversations(): void
    {
        $model = $this->scriptModel([[self::say('Hello.')], [self::say('Hello again.')], [self::say('Hello.')]]);
        $first = $this->ask('Hi');
        $this->app->instance(Toolbox::class, new Toolbox([]));
        File::partialMock()->shouldReceive('get')->andReturn('New rules.');

        $this->ask('Still there?', $first->conversation->fresh());
        $this->ask('Hi');

        [$before, $after, $new] = $model->setups;
        $this->assertStringContainsString('Northbeam Coffee', $before[0]);
        $this->assertSame($before, $after);
        $this->assertSame(['New rules.', []], $new);
    }

    public function test_a_failed_job_is_recorded(): void
    {
        config(['queue.default' => 'database']);
        AnswerMessage::dispatch(0);
        Artisan::call('queue:work', ['--once' => true]);

        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_every_request_is_priced(): void
    {
        $this->scriptModel([[self::say('Hello.')]]);
        $this->ask('Hi');

        $this->assertSame(4000 + 2000 + 400 + 2000, (int) ModelRequest::sole()->cost_microusd);
    }

    public function test_a_model_without_a_price_is_refused(): void
    {
        config(['assistant.model' => 'claude-next', 'assistant.api_key' => 'test']);
        $this->app->forgetInstance(ModelClient::class);

        $this->expectExceptionMessage('Add the price of claude-next');
        app(ModelClient::class);
    }

    public static function badEndings(): array
    {
        return [
            'refusal' => [['refusal']],
            'token limit' => [['max_tokens']],
            'broken schema' => [['schema_enforcement_failed']],
            'endless loop' => [array_fill(0, 20, [self::toolCall('list_orders', ['limit' => 1])])],
            'model is down' => [[]],
        ];
    }

    #[DataProvider('badEndings')]
    public function test_a_failed_answer_goes_to_a_person(array $steps): void
    {
        $this->scriptModel($steps);
        $conversation = User::factory()->create()->conversations()->create();
        try {
            $this->ask('Hi', $conversation);
        } catch (RuntimeException) {
        }

        $reply = $conversation->messages()->get()->last();
        $this->assertSame(MessageStatus::Failed, $reply->status);
        $this->assertStringContainsString('passed it to our support team', $reply->text());
        $this->assertNotNull($conversation->refresh()->handed_off_at);

        $model = $this->scriptModel([[self::say('Hello again.')]]);
        $this->assertSame('Hello again.', $this->ask('Still there?', $conversation)->text());
        $this->assertSame(['user', 'user'], array_column($model->received[0], 'role'));
    }

    public function test_a_tool_call_in_a_cut_off_reply_is_not_run(): void
    {
        $order = Order::factory()->create();
        $call = self::toolCall('request_refund', ['order_number' => $order->number, 'items' => [['sku' => 'KETTLE', 'quantity' => 1]], 'reason' => 'damaged']);
        $this->scriptModel([new ModelReply('claude-opus-5-6', 'max_tokens', [$call])]);

        $this->ask('One kettle is broken', $order->user->conversations()->create());

        $this->assertDatabaseEmpty('refunds');
    }

    public function test_the_daily_budget_stops_the_assistant(): void
    {
        config(['assistant.daily_budget_usd' => 0.008]);
        $model = $this->scriptModel([[self::say('One.')], [self::say('Two.')]]);
        $first = $this->ask('Hi');
        $second = $this->ask('Hi again', $first->conversation);

        $this->assertSame(MessageStatus::Done, $first->status);
        $this->assertSame(MessageStatus::Failed, $second->status);
        $this->assertCount(1, $model->received);
    }

    public function test_a_second_message_waits_for_the_first_answer(): void
    {
        $this->scriptModel([]);
        $conversation = User::factory()->create()->conversations()->create();
        app(Assistant::class)->ask($conversation, 'One');

        $this->assertThrows(
            fn () => DB::transaction(fn () => app(Assistant::class)->ask($conversation, 'Two')),
            UniqueConstraintViolationException::class,
        );
        $this->assertSame(2, $conversation->messages()->count());
    }

    public function test_a_broken_search_does_not_break_the_answer(): void
    {
        Http::fake(['embeddings.test/*' => Http::response(status: 500)]);
        $model = $this->scriptModel([[self::toolCall('search_help', ['query' => 'x'])], [self::say('Sorry.')]]);

        $this->assertSame('Sorry.', $this->ask('Hi')->text());
        $this->assertStringContainsString('temporarily unavailable', $model->lastToolOutput());
    }

    public function test_a_refund_request_names_its_conversation(): void
    {
        $order = Order::factory()->create();
        $conversation = $order->user->conversations()->create();
        $this->scriptModel([
            [self::toolCall('request_refund', ['order_number' => $order->number, 'items' => [['sku' => 'KETTLE', 'quantity' => 2]], 'reason' => 'damaged'])],
            [self::say('Sent for review.')],
        ]);

        $this->ask('Both kettles are broken', $conversation);

        $this->assertDatabaseHas('refunds', ['conversation_id' => $conversation->id, 'amount_cents' => 16000, 'status' => 'pending']);
    }
}
