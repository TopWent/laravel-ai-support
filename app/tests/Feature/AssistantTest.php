<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
use App\Assistant\ClaudeClient;
use App\Assistant\DemoModel;
use App\Assistant\ModelClient;
use App\Assistant\ModelReply;
use App\Assistant\Toolbox;
use App\Enums\MessageStatus;
use App\Enums\RefundReason;
use App\Jobs\AnswerMessage;
use App\Livewire\Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModelRequest;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use App\Refunds\Refunds;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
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
                    ['type' => 'search_result_location', 'source' => '/help/warranty', 'title' => 'Warranty', 'cited_text' => 'covered'],
                    ['type' => 'search_result_location', 'source' => '/help/warranty', 'title' => 'Warranty', 'cited_text' => '3 years'],
                ]],
                self::say('.'),
            ],
        ]);

        $reply = $this->ask('How long is the warranty?');

        $this->assertEquals([[
            'type' => 'search_result', 'source' => '/help/warranty', 'title' => 'Warranty',
            'content' => [['type' => 'text', 'text' => "Warranty\nGrinders are covered for 3 years."]], 'citations' => ['enabled' => true],
        ]], json_decode($model->lastToolOutput(), true)[0]['content']);
        $this->assertSame('Your grinder is covered for 3 years.', $reply->text());
        $this->assertSame([['title' => 'Warranty', 'url' => '/help/warranty']], $reply->segments[1]['sources']);
    }

    public function test_the_model_is_told_when_nothing_was_found(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(2);
        $model = $this->scriptModel([[self::toolCall('search_help', ['query' => 'opening hours'])], [self::say("I don't know.")]]);

        $this->ask('When do you open?');

        $this->assertStringContainsString('Nothing in the help center answers this.', $model->lastToolOutput());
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
        $this->app->instance(Toolbox::class, new Toolbox);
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

    public function test_retrying_an_old_job_does_not_rewrite_the_conversation(): void
    {
        $this->scriptModel(['max_tokens', [self::say('Hello.')], [self::say('Too late.')]]);
        $old = $this->ask('Hi');
        $this->ask('Hi again', $old->conversation);

        AnswerMessage::dispatchSync($old->id);

        $this->assertSame(MessageStatus::Failed, $old->refresh()->status);
        $this->assertStringNotContainsString('Too late', json_encode($old->turns));
    }

    public function test_a_wrong_model_name_does_not_leave_the_customer_waiting(): void
    {
        $this->app->forgetInstance(ModelClient::class);
        config(['assistant.model' => 'claude-next', 'assistant.api_key' => 'test', 'queue.default' => 'database']);

        Livewire::actingAs(User::factory()->create())->test(Chat::class)->set('text', 'Hi')->call('send')->assertHasNoErrors();
        Artisan::call('queue:work', ['--once' => true]);

        $this->assertSame(MessageStatus::Failed, Message::latest('id')->first()->status);
        $this->assertNotNull(Conversation::sole()->handed_off_at);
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

    public function test_without_a_key_only_the_demo_answers(): void
    {
        $this->app->forgetInstance(ModelClient::class);

        foreach ([['', true, DemoModel::class], ['key', true, ClaudeClient::class], ['', false, ClaudeClient::class]] as [$key, $demo, $class]) {
            config(['assistant.api_key' => $key, 'app.demo' => $demo]);
            $this->assertInstanceOf($class, app(ModelClient::class));
        }
    }

    public static function badEndings(): array
    {
        return [
            'refusal' => [['refusal'], 'no answer (refusal)'],
            'token limit' => [['max_tokens'], 'no answer (max_tokens)'],
            'broken schema' => [['schema_enforcement_failed'], 'no answer (schema_enforcement_failed)'],
            'empty answer' => [[[]], 'no answer (end_turn)'],
            'silent after a tool' => [[[self::toolCall('list_orders', ['limit' => 1])], [], []], 'no answer (end_turn)'],
            'blank answer' => [[[self::say("\n")]], 'no answer (end_turn)'],
            'only thinking' => [[[['type' => 'thinking', 'thinking' => '', 'signature' => 'abc']]], 'no answer (end_turn)'],
            'endless loop' => [array_fill(0, 20, [self::toolCall('list_orders', ['limit' => 1])]), 'too many steps'],
            'model is down' => [[], 'Technical error.'],
        ];
    }

    #[DataProvider('badEndings')]
    public function test_a_failed_answer_goes_to_a_person(array $steps, string $reason): void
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
        $this->assertStringContainsString($reason, $conversation->hand_off_reason);

        $this->scriptModel([[self::say('Hello again.')]]);
        $this->assertSame('Hello again.', $this->ask('Still there?', $conversation)->text());
    }

    public function test_the_model_is_asked_to_go_on_when_it_says_nothing_after_a_tool(): void
    {
        $model = $this->scriptModel([[self::toolCall('list_orders', ['limit' => 1])], [], [self::say('You have no orders.')]]);
        $reply = $this->ask('Any orders?');

        $this->assertSame('You have no orders.', $reply->text());
        $this->assertSame(['role' => 'user', 'content' => 'Please continue.'], end($model->received[2]));
        $this->assertNull($reply->conversation->handed_off_at);
    }

    public function test_blank_text_is_not_sent_back(): void
    {
        $call = self::toolCall('list_orders', ['limit' => 1]);
        $model = $this->scriptModel([
            [self::say(''), $call],
            [self::say('No orders.'), self::say("\n\n"), self::say('Anything else?')],
            [self::say('Bye.')],
        ]);
        $first = $this->ask('Any orders?');
        $this->ask('No', $first->conversation);

        $this->assertSame("No orders.\n\nAnything else?", $first->text());
        $this->assertSame([$call], $model->received[2][1]['content']);
        $this->assertSame([self::say('No orders.'), self::say('Anything else?')], $model->received[2][3]['content']);
    }

    public function test_a_second_problem_is_handed_off_too(): void
    {
        $this->freezeSecond();
        $conversation = User::factory()->create()->conversations()->create();
        $since = now();
        foreach (['Broken grinder.', 'Wrong address.', 'Wrong address.'] as $reason) {
            $this->scriptModel([[self::toolCall('hand_off', ['reason' => $reason])], [self::say('Done.')]]);
            $this->ask('I need a person', $conversation->refresh());
            $this->travel(5)->minutes();
        }

        $this->assertSame('Broken grinder. Wrong address.', $conversation->refresh()->hand_off_reason);
        $this->assertEquals($since, $conversation->handed_off_at);
    }

    public function test_an_outage_is_noted_once(): void
    {
        $conversation = User::factory()->create()->conversations()->create();
        foreach (['req_1', 'req_2'] as $request) {
            $this->scriptModel([new RuntimeException("Overloaded ({$request})")]);
            $this->assertThrows(fn () => $this->ask('Hi', $conversation), RuntimeException::class);
        }

        $this->assertSame('Technical error.', $conversation->refresh()->hand_off_reason);
    }

    public function test_what_the_model_is_told_about_orders(): void
    {
        $this->travelTo('2026-03-11 02:00');
        $order = Order::factory()->create(['number' => 'NB-1', 'tracking_number' => '1Z9', 'customer_note' => 'Ring twice.']);
        app(Refunds::class)->request($order->user, 'NB-1', ['KETTLE' => 1], RefundReason::Damaged);
        $model = $this->scriptModel([
            [self::toolCall('list_orders', ['limit' => 1]), self::toolCall('get_order', ['order_number' => 'nb-1'])],
            [self::say('Yes.')],
        ]);
        $this->ask('Can I still return it?', $order->user->conversations()->create());

        [$list, $details] = array_map(
            fn (array $result) => json_decode($result['content'][0]['text'], true),
            json_decode($model->lastToolOutput(), true),
        );
        $this->assertEquals(['today' => '2026-03-10', 'orders' => [[
            'number' => 'NB-1', 'status' => 'delivered', 'placed_on' => '2026-03-02', 'total_usd' => 205,
            'items' => ['Gooseneck kettle', 'Brew scale'],
        ]]], $list);
        $this->assertEquals([
            'today' => '2026-03-10', 'number' => 'NB-1', 'status' => 'delivered',
            'placed_on' => '2026-03-02', 'delivered_on' => '2026-03-06', 'tracking_number' => '1Z9',
            'total_usd' => 205, 'customer_note' => 'Ring twice.',
            'items' => [
                ['sku' => 'KETTLE', 'name' => 'Gooseneck kettle', 'quantity' => 2, 'unit_price_usd' => 80],
                ['sku' => 'SCALE', 'name' => 'Brew scale', 'quantity' => 1, 'unit_price_usd' => 45],
            ],
            'refunds' => [['status' => 'pending', 'amount_usd' => 80, 'items' => [['sku' => 'KETTLE', 'quantity' => 1]]]],
        ], $details);
    }

    public static function demoQuestions(): array
    {
        return [
            'an order' => ['Where is nb-1?', 'Order NB-1 is delivered. The tracking number is 1Z9.'],
            'someone else\'s order' => ['Where is NB-2?', 'There is no order NB-2 on this account.'],
            'all orders' => ['Show my orders', "Your recent orders:\nNB-1: delivered, \$205"],
            'a refund' => ['Refund the SCALE in NB-1, it is bent', 'I have sent a refund request for $45. A person on our team will review it.'],
            'a person' => ['Can I talk to a human?', 'The support team will reply by email within one business day.'],
            'an article' => ['How long is the warranty?', 'Grinders are covered for 3 years.'],
            'anything else' => ['When do you open?', "I don't know, and the help center doesn't say. Would you like me to pass this to a person?"],
        ];
    }

    #[DataProvider('demoQuestions')]
    public function test_the_demo_answers(string $question, string $answer): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(str_contains($question, 'warranty') ? 1 : 2);
        $order = Order::factory()->create(['number' => 'NB-1', 'tracking_number' => '1Z9']);
        Order::factory()->create(['number' => 'NB-2']);
        $this->app->instance(ModelClient::class, new DemoModel);

        $this->assertSame($answer, $this->ask($question, $order->user->conversations()->create())->text());
    }

    public function test_the_demo_keeps_its_offer(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(2);
        $this->app->instance(ModelClient::class, new DemoModel);
        $conversation = User::factory()->create()->conversations()->create();

        $this->assertSame('You have no orders yet.', $this->ask('Show my orders', $conversation)->text());
        $this->ask('Yes', $conversation);
        $this->assertNull($conversation->refresh()->handed_off_at);
        $this->ask('Yes, please', $conversation);
        $this->assertNotNull($conversation->refresh()->handed_off_at);
    }

    public function test_the_demo_refunds_only_what_was_named(): void
    {
        $order = Order::factory()->create(['number' => 'NB-1']);
        $this->app->instance(ModelClient::class, new DemoModel);
        $conversation = $order->user->conversations()->create();

        $this->ask("I don't want a refund for NB-1", $conversation);
        $this->assertDatabaseEmpty('refunds');

        $this->ask('Refund the scale in NB-1, it is broken', $conversation);
        $this->assertSame(4500, Refund::sole()->amount_cents);
    }

    public function test_a_failed_answer_remembers_what_its_tools_did(): void
    {
        $order = Order::factory()->create();
        $conversation = $order->user->conversations()->create();
        $model = $this->scriptModel([
            [self::refundCall($order->number, 'KETTLE')],
            'max_tokens',
            [self::say('It is waiting for review.')],
        ]);
        $this->ask('One kettle is broken', $conversation);
        $this->ask('Did that work?', $conversation);

        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($model->received[2], 'role'));
        $this->assertStringContainsString('waiting for a person', json_encode($model->received[2][2]));
        $this->assertStringContainsString('passed it to our support team', $model->received[2][3]['content']);
    }

    public function test_a_refused_question_is_not_sent_again(): void
    {
        $conversation = User::factory()->create()->conversations()->create();
        $model = $this->scriptModel([
            [self::say('Hello.')],
            [self::toolCall('list_orders', ['limit' => 1])],
            'refusal',
            [self::say('Sure.')],
        ]);
        foreach (['Hi', 'Something bad', 'Something good'] as $text) {
            $this->ask($text, $conversation);
        }

        $this->assertSame(['Hi', [self::say('Hello.')], 'Something good'], array_column($model->received[3], 'content'));
    }

    public function test_a_tool_call_in_a_cut_off_reply_is_not_run(): void
    {
        $order = Order::factory()->create();
        $this->scriptModel([
            new ModelReply('claude-opus-5-6', 'max_tokens', [self::refundCall($order->number, 'KETTLE')]),
        ]);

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

    public function test_one_customer_cannot_spend_the_whole_budget(): void
    {
        config(['assistant.daily_budget_per_customer_usd' => 0.008]);
        $this->scriptModel([[self::say('One.')], [self::say('Two.')]]);
        $first = $this->ask('Hi');

        $this->assertSame(MessageStatus::Failed, $this->ask('Hi again', $first->conversation->user->conversations()->create())->status);
        $this->assertSame('Two.', $this->ask('Hi')->text());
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
        Exceptions::fake();
        Http::fake(['embeddings.test/*' => Http::response(status: 500)]);
        $model = $this->scriptModel([[self::toolCall('search_help', ['query' => 'x'])], [self::say('Sorry.')]]);

        $this->assertSame('Sorry.', $this->ask('Hi')->text());
        $this->assertStringContainsString('temporarily unavailable', $model->lastToolOutput());
        Exceptions::assertReported(RequestException::class);
    }

    public function test_a_refund_request_names_its_conversation(): void
    {
        $order = Order::factory()->create();
        $conversation = $order->user->conversations()->create();
        $this->scriptModel([
            [self::refundCall($order->number, 'KETTLE', quantity: 2)],
            [self::say('Sent for review.')],
        ]);

        $this->ask('Both kettles are broken', $conversation);

        $this->assertDatabaseHas('refunds', ['conversation_id' => $conversation->id, 'amount_cents' => 16000, 'status' => 'pending']);
    }
}
