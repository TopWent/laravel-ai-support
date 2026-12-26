<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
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
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private function useDemo(): void
    {
        config(['ai.providers.openrouter.key' => null, 'app.demo' => true]);
    }

    public function test_it_answers_from_an_article_and_links_it(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::article('returns', 'You can return it.', axis: 1, published: false);
        self::questionPointsTo(1);
        $this->modelReplies(
            self::toolCall('search_help', ['query' => 'grinder warranty']),
            self::say('Your grinder is covered for 3 years [warranty]. You can also return it [returns].'),
        );

        $reply = $this->ask('How long is the warranty?');

        $this->assertSame(
            '{"passages":[{"article":"warranty","title":"Warranty","text":"Warranty\nGrinders are covered for 3 years."}]}',
            $this->lastToolOutput(),
        );
        $this->assertSame('Your grinder is covered for 3 years. You can also return it.', $reply->text());
        $this->assertSame([['title' => 'Warranty', 'url' => '/help/warranty']], $reply->sources(), 'the search did not return the other article');
    }

    public function test_the_model_is_told_when_nothing_was_found(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(2);
        $this->modelReplies(self::toolCall('search_help', ['query' => 'opening hours']), self::say("I don't know."));

        $this->ask('When do you open?');

        $this->assertSame('{"result":"Nothing in the help center answers this."}', $this->lastToolOutput());
    }

    public function test_the_model_remembers_what_was_said_and_its_sources(): void
    {
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(1);
        $this->modelReplies(
            self::toolCall('search_help', ['query' => 'grinder warranty']),
            self::say('For 3 years [warranty].'),
            self::say('Yes, 3 years [warranty].'),
        );
        $first = $this->ask('How long is the warranty?');
        $second = $this->ask('Are you sure?', $first->conversation);

        $this->assertSame([
            ['role' => 'user', 'content' => 'How long is the warranty?'],
            ['role' => 'assistant', 'content' => 'For 3 years [warranty].'],
            ['role' => 'user', 'content' => 'Are you sure?'],
        ], array_slice($this->sentToModel()[2], 1));
        $this->assertSame('Warranty', $second->sources()[0]['title']);
    }

    public function test_a_reply_with_two_tool_calls(): void
    {
        $both = self::toolCall('list_orders');
        $both['choices'][0]['message']['tool_calls'][] = self::toolCall('hand_off', ['reason' => 'Broken grinder.'])['choices'][0]['message']['tool_calls'][0];
        $this->modelReplies($both, self::say('Done.'));

        $reply = $this->ask('Show my orders and get me a person');

        $this->assertSame('Done.', $reply->text());
        $this->assertSame(['list_orders', 'hand_off'], $reply->toolCalls->pluck('name')->all());
        $this->assertSame(
            array_column($both['choices'][0]['message']['tool_calls'], 'id'),
            array_column($this->sentToModel()[1], 'tool_call_id'),
        );
    }

    public function test_only_the_latest_messages_that_fit_are_sent(): void
    {
        config(['assistant.max_history_tokens' => 12]);
        $this->modelReplies(self::say('First answer.'), self::say('Second answer.'), self::say('Third answer.'));
        $conversation = User::factory()->create()->conversations()->create();
        foreach (['First question?', 'Second question?', 'Third question?'] as $text) {
            $this->ask($text, $conversation);
        }

        $this->assertSame(
            ['Second question?', 'Second answer.', 'Third question?'],
            array_column(array_slice($this->sentToModel()[2], 1), 'content'),
        );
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
        $this->modelReplies(self::say('Hel', 'length'), self::say('Hello.'), self::say('Too late.'));
        $old = $this->ask('Hi');
        $this->ask('Hi again', $old->conversation);

        AnswerMessage::dispatchSync($old->id);

        $this->assertSame(MessageStatus::Failed, $old->refresh()->status);
        $this->assertCount(2, $this->sentToModel());
    }

    public function test_a_model_without_a_price_is_not_used(): void
    {
        config(['assistant.models' => ['openrouter' => 'some/new-model'], 'queue.default' => 'database']);
        Exceptions::fake();

        Livewire::actingAs(User::factory()->create())->test(Chat::class)->set('text', 'Hi')->call('send')->assertHasNoErrors();
        Artisan::call('queue:work', ['--once' => true]);

        Exceptions::assertReported(fn (\LogicException $e) => $e->getMessage() === 'Add the price of some/new-model to config/assistant.php.');
        $this->assertSame([], $this->sentToModel());
        $this->assertSame(MessageStatus::Failed, Message::latest('id')->first()->status);
        $this->assertSame('Technical error.', Conversation::sole()->hand_off_reason);
    }

    public function test_every_request_is_priced(): void
    {
        $this->modelReplies(self::toolCall('list_orders'), self::say('You have no orders.'));
        $this->ask('My orders?');

        $this->assertSame([2000, 2000], ModelRequest::pluck('cost_microusd')->all());
    }

    public function test_without_a_key_only_the_demo_answers(): void
    {
        config(['app.demo' => true]);
        $this->assertSame(['openrouter' => 'mistralai/mistral-5-flash'], app(Assistant::class)->models());
        config(['ai.providers.openrouter.key' => '']);
        $this->assertSame(['demo' => 'demo-rules'], app(Assistant::class)->models());
        config(['app.demo' => false]);
        $this->assertSame([], app(Assistant::class)->models());
    }

    public static function badEndings(): array
    {
        return [
            'refusal' => [[self::say('', 'content_filter')], 'No model could answer.'],
            'token limit' => [[self::say('Your order is', 'length')], 'No model could answer.'],
            'empty answer' => [[self::say('')], 'No model could answer.'],
            'blank answer' => [[self::say("\n")], 'No model could answer.'],
            'only a source' => [[self::say('[returns].')], 'No model could answer.'],
            'silent after a tool' => [[self::toolCall('list_orders'), self::say('')], 'No model could answer.'],
            'stopped before the tool ran' => [[self::toolCall('list_orders', finishReason: 'stop', text: 'Let me look.')], 'No model could answer.'],
            'endless loop' => [array_fill(0, 20, self::toolCall('list_orders')), 'The assistant needed too many steps.'],
        ];
    }

    #[DataProvider('badEndings')]
    public function test_a_failed_answer_goes_to_a_person(array $replies, string $reason): void
    {
        $this->modelReplies(...$replies);
        $reply = $this->ask('Hi');

        $this->assertSame(MessageStatus::Failed, $reply->status);
        $this->assertStringContainsString('passed it to our support team', $reply->text());
        $this->assertNotNull($reply->conversation->handed_off_at);
        $this->assertSame($reason, $reply->conversation->hand_off_reason);
        $this->assertCount(min(count($replies), 8), $this->sentToModel());
    }

    public function test_the_conversation_goes_on_after_a_failure(): void
    {
        $this->modelReplies(self::say('Hel', 'length'), self::say('Hello again.'));
        $failed = $this->ask('Hi');

        $this->assertSame('Hello again.', $this->ask('Still there?', $failed->conversation)->text());
        $this->assertStringContainsString('passed it to our support team', $this->sentToModel()[1][2]['content']);
    }

    public function test_a_second_problem_is_handed_off_too(): void
    {
        $this->freezeSecond();
        $conversation = User::factory()->create()->conversations()->create();
        $since = now();
        foreach (['Broken grinder.', 'Wrong address.', 'Wrong address.'] as $reason) {
            $this->modelReplies(self::toolCall('hand_off', ['reason' => $reason]), self::say('Done.'));
            $this->ask('I need a person', $conversation->refresh());
            $this->travel(5)->minutes();
        }

        $this->assertSame('Broken grinder. Wrong address.', $conversation->refresh()->hand_off_reason);
        $this->assertEquals($since, $conversation->handed_off_at);
    }

    public function test_what_the_model_is_told_about_orders(): void
    {
        $this->travelTo('2026-03-11 02:00');
        $order = Order::factory()->create(['number' => 'NB-1', 'tracking_number' => '1Z9', 'customer_note' => 'Ring twice.']);
        app(Refunds::class)->request($order->user, 'NB-1', ['KETTLE' => 1], RefundReason::Damaged);
        $this->modelReplies(self::toolCall('list_orders'), self::toolCall('get_order', ['order_number' => 'nb-1']), self::say('Yes.'));
        $this->ask('Can I still return it?', $order->user->conversations()->create());

        [, $list, $details] = $this->sentToModel();
        $this->assertEquals(['today' => '2026-03-10', 'orders' => [[
            'number' => 'NB-1', 'status' => 'delivered', 'placed_on' => '2026-03-02', 'total_usd' => 205,
            'items' => ['Gooseneck kettle', 'Brew scale'],
        ]]], json_decode(last($list)['content'], true));
        $this->assertEquals([
            'today' => '2026-03-10', 'number' => 'NB-1', 'status' => 'delivered',
            'placed_on' => '2026-03-02', 'delivered_on' => '2026-03-06', 'tracking_number' => '1Z9',
            'total_usd' => 205, 'customer_note' => 'Ring twice.',
            'items' => [
                ['sku' => 'KETTLE', 'name' => 'Gooseneck kettle', 'quantity' => 2, 'unit_price_usd' => 80],
                ['sku' => 'SCALE', 'name' => 'Brew scale', 'quantity' => 1, 'unit_price_usd' => 45],
            ],
            'refunds' => [['status' => 'pending', 'amount_usd' => 80, 'items' => [['sku' => 'KETTLE', 'quantity' => 1]]]],
        ], json_decode(last($details)['content'], true));
    }

    public static function demoQuestions(): array
    {
        return [
            'an order' => ['Where is nb-1?', 'Order NB-1 is delivered. The tracking number is 1Z9.'],
            'someone else\'s order' => ['Where is NB-2?', 'There is no order NB-2 on this account.'],
            'all orders' => ['Show my orders', "Your recent orders:\nNB-1: delivered, \$205"],
            'a refund' => ['Refund the SCALE in NB-1, it is bent', 'I have sent a refund request for $45. A person on our team will review it.'],
            'a person' => ['Can I talk to a human?', 'The support team will reply by email within one business day.'],
            'an article' => ['How long is the warranty?', 'Grinders are covered for 3 years.', 'Warranty'],
            'anything else' => ['When do you open?', "I don't know, and the help center doesn't say. Would you like me to pass this to a person?"],
        ];
    }

    #[DataProvider('demoQuestions')]
    public function test_the_demo_answers(string $question, string $answer, ?string $source = null): void
    {
        $this->useDemo();
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(str_contains($question, 'warranty') ? 1 : 2);
        $order = Order::factory()->create(['number' => 'NB-1', 'tracking_number' => '1Z9']);
        Order::factory()->create(['number' => 'NB-2']);

        $reply = $this->ask($question, $order->user->conversations()->create());
        $this->assertSame($answer, $reply->text());
        $this->assertSame(array_filter([$source]), array_column($reply->sources(), 'title'));
    }

    public function test_the_demo_keeps_its_offer(): void
    {
        $this->useDemo();
        self::article('warranty', 'Grinders are covered for 3 years.', axis: 1);
        self::questionPointsTo(2);
        $conversation = User::factory()->create()->conversations()->create();

        $this->assertSame('You have no orders yet.', $this->ask('Show my orders', $conversation)->text());
        $this->ask('Yes', $conversation);
        $this->assertNull($conversation->refresh()->handed_off_at);
        $this->ask('Yes, please', $conversation);
        $this->assertNotNull($conversation->refresh()->handed_off_at);
    }

    public function test_the_demo_refunds_only_what_was_named(): void
    {
        $this->useDemo();
        $order = Order::factory()->create(['number' => 'NB-1']);
        $conversation = $order->user->conversations()->create();

        $this->ask("I don't want a refund for NB-1", $conversation);
        $this->assertDatabaseEmpty('refunds');

        $this->ask('Refund the scale in NB-1, it is broken', $conversation);
        $this->assertSame(4500, Refund::sole()->amount_cents);
    }

    public function test_a_refused_question_is_not_sent_again(): void
    {
        $conversation = User::factory()->create()->conversations()->create();
        $this->modelReplies(
            self::say('Hello.'),
            self::toolCall('list_orders'),
            self::say('', 'content_filter'),
            self::say('Sure.'),
        );
        foreach (['Hi', 'Something bad', 'Something good'] as $text) {
            $this->ask($text, $conversation);
        }

        $this->assertSame(['Hi', 'Hello.', 'Something good'], array_column(array_slice($this->sentToModel()[3], 1), 'content'));
    }

    public function test_a_tool_call_in_a_cut_off_reply_is_not_run(): void
    {
        $order = Order::factory()->create();
        $this->modelReplies(self::refundCall($order->number, 'KETTLE', finishReason: 'length'));

        $this->ask('One kettle is broken', $order->user->conversations()->create());

        $this->assertDatabaseEmpty('refunds');
    }

    public function test_the_daily_budget_stops_the_assistant_until_midnight_in_the_shop(): void
    {
        config(['assistant.daily_budget_usd' => 0.002]);
        $this->modelReplies(self::say('One.'), self::say('Two.'));

        $this->travelTo('2026-03-11 03:59');
        $first = $this->ask('Hi');
        $this->assertSame('One.', $first->text());
        $this->assertSame(MessageStatus::Failed, $this->ask('Hi again', $first->conversation)->status);

        $this->travelTo('2026-03-11 04:00');
        $this->assertSame('Two.', $this->ask('Hi')->text());
    }

    public function test_one_customer_cannot_spend_the_whole_budget(): void
    {
        config(['assistant.daily_budget_per_customer_usd' => 0.002]);
        $this->modelReplies(self::say('One.'), self::say('Two.'));
        $first = $this->ask('Hi');

        $this->assertSame(MessageStatus::Failed, $this->ask('Hi again', $first->conversation->user->conversations()->create())->status);
        $this->assertSame('Two.', $this->ask('Hi')->text());
    }

    public function test_a_second_message_waits_for_the_first_answer(): void
    {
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
        $this->modelReplies(self::toolCall('search_help', ['query' => 'x']), self::say('Sorry.'));

        $this->assertSame('Sorry.', $this->ask('Hi')->text());
        $this->assertSame('{"error":"This is temporarily unavailable."}', $this->lastToolOutput());
        Exceptions::assertReported(RequestException::class);
    }

    public function test_a_refund_request_names_its_conversation(): void
    {
        $order = Order::factory()->create();
        $conversation = $order->user->conversations()->create();
        $this->modelReplies(self::refundCall($order->number, 'KETTLE', quantity: 2), self::say('Sent for review.'));

        $this->ask('Both kettles are broken', $conversation);

        $this->assertDatabaseHas('refunds', ['conversation_id' => $conversation->id, 'amount_cents' => 16000, 'status' => 'pending']);
    }
}
