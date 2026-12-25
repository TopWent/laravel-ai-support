<?php

namespace Tests\Feature;

use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Jobs\AnswerMessage;
use App\Livewire\Articles;
use App\Livewire\Chat;
use App\Livewire\RefundQueue;
use App\Models\Article;
use App\Models\AuditEntry;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use App\Refunds\Refunds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class PagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_cannot_open_staff_pages(): void
    {
        $conversation = User::factory()->create()->conversations()->create();
        $urls = ['/staff/refunds', '/staff/articles', '/staff/conversations', "/staff/conversations/{$conversation->id}"];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect('/login');
        }
        $this->actingAs(User::factory()->create());
        foreach ($urls as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->actingAs(User::factory()->staff()->create());
        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_the_demo_says_that_it_is_one(): void
    {
        config(['app.demo' => true]);
        $this->get('/login')->assertDontSee('No API key is set');

        config(['ai.providers.openrouter.key' => null]);
        $this->get('/login')->assertSee('No API key is set');
    }

    public function test_login(): void
    {
        $user = User::factory()->create();
        $this->post('/login')->assertSessionHasErrors(['email', 'password']);
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $session = session()->getId();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($session, session()->getId());

        session(['leftover' => 1]);
        $this->post('/logout')->assertRedirect('/login')->assertSessionMissing('leftover');
        $this->assertGuest();
    }

    public function test_passwords_cannot_be_guessed_quickly(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/login', ['email' => 'a@example.com', 'password' => "guess {$i}"])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'a@example.com', 'password' => 'guess'])->assertTooManyRequests();
    }

    public function test_login_opens_the_page_for_the_role(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->post('/login', ['email' => User::factory()->staff()->create()->email, 'password' => 'password'])
            ->assertRedirect('/staff/refunds');
        $this->post('/logout');

        $this->get('/staff/refunds')->assertRedirect('/login')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->post('/login', ['email' => User::factory()->create()->email, 'password' => 'password'])->assertRedirect('/');
    }

    public function test_a_message_is_queued_and_shown(): void
    {
        Queue::fake();
        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', '  Where is my order?  ')->call('send')
            ->assertHasNoErrors()->assertSet('text', '')
            ->assertSee('Where is my order?')->assertSee('Thinking')
            ->set('text', 'Hello?')->call('send')
            ->assertHasErrors('text')->assertSet('text', 'Hello?');

        Queue::assertPushed(AnswerMessage::class, 1);
    }

    public function test_a_tab_keeps_its_conversation(): void
    {
        $this->modelReplies(self::say('Which one?'), self::say('Hello.'), self::say('Done.'));
        $user = User::factory()->create();
        $first = Livewire::actingAs($user)->test(Chat::class)->set('text', 'Refund a kettle')->call('send');
        $second = Livewire::actingAs($user)->test(Chat::class)->assertSee('Which one?')
            ->call('startOver')->assertDontSee('Which one?')
            ->set('text', 'Hi')->call('send')->assertSee('Hello.');

        $first->set('text', 'The red one')->call('send')->assertSee('Which one?')->assertSee('Done.');
        $second->call('$refresh')->assertDontSee('The red one');
        $this->assertSame([4, 2], $user->conversations()->oldest('id')->withCount('messages')->pluck('messages_count')->all());
    }

    public function test_a_chat_is_private(): void
    {
        $this->modelReplies(self::say('Your code is 1234.'));
        $owner = User::factory()->create();
        $chat = Livewire::actingAs($owner)->test(Chat::class)->set('text', 'Hi')->call('send')->assertSee('1234');

        $this->actingAs(User::factory()->create());
        $chat->call('$refresh')->assertDontSee('1234');
        $this->assertThrows(
            fn () => Livewire::test(Chat::class)->set('conversationId', $owner->conversations()->value('id')),
            CannotUpdateLockedPropertyException::class,
        );
    }

    public function test_a_source_mark_does_not_split_the_sentence(): void
    {
        self::article('warranty', 'For 3 years, parts too.', axis: 1);
        self::article('care', 'Descaling is not covered.', axis: 1);
        self::questionPointsTo(1);
        $this->modelReplies(
            self::toolCall('search_help', ['query' => 'warranty']),
            self::say('Covered for 3 years [warranty], parts too [warranty], but not descaling [care].'),
        );

        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', 'Hi')->call('send')
            ->assertSeeText('Covered for 3 years1, parts too1, but not descaling2.');
    }

    public function test_message_limits(): void
    {
        $this->modelReplies(self::say('Hello.'), self::say('Hello again.'));
        config(['assistant.max_messages_per_minute' => 1]);
        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', "\u{A0} ")->call('send')->assertHasErrors('text')
            ->set('text', str_repeat('a', 2001))->call('send')->assertHasErrors('text')
            ->set('text', 'Hi')->call('send')->assertHasNoErrors()
            ->set('text', 'Hi')->call('send')->assertSee('Too many messages')
            ->call('startOver')->assertHasNoErrors();
        $this->assertDatabaseCount('messages', 2);

        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', 'Hi')->call('send')->assertHasNoErrors()->assertSee('Hello again.');
    }

    public function test_model_output_is_not_html(): void
    {
        $this->modelReplies(self::say('<img src=x onerror=alert(1)> ![x](https://evil.example/?q=secret)'));

        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', 'Hi')->call('send')
            ->assertSeeHtml('&lt;img src=x onerror=alert(1)&gt;')
            ->assertDontSeeHtml('<img');
    }

    public function test_staff_approve_a_refund(): void
    {
        $order = Order::factory()->create();
        $this->modelReplies(self::refundCall($order->number, 'SCALE'), self::say('Sent for review.'));
        Livewire::actingAs($order->user)->test(Chat::class)->set('text', 'My scale is broken')->call('send')
            ->assertSee('Waiting for review')->assertSeeHtml('wire:poll');

        Livewire::actingAs(User::factory()->staff()->create())->test(RefundQueue::class)
            ->assertSee($order->number)->assertSee('$45.00')
            ->call('decide', Refund::sole()->id, true)
            ->assertSee('Nothing to review')->assertSee('Paid')
            ->call('decide', Refund::sole()->id, false)
            ->assertDispatched('toast-show', slots: ['text' => 'This refund has already been decided.']);

        Livewire::actingAs($order->user)->test(Chat::class)->assertSee('Paid')->assertDontSeeHtml('wire:poll');
    }

    public function test_staff_decline_a_refund(): void
    {
        Queue::fake();
        $order = Order::factory()->create();
        $refunds = app(Refunds::class);
        $kettle = $refunds->request($order->user, $order->number, ['KETTLE' => 1], RefundReason::WrongItem);
        $scale = $refunds->request($order->user, $order->number, ['SCALE' => 1], RefundReason::Damaged);

        Livewire::actingAs(User::factory()->staff()->create())->test(RefundQueue::class)
            ->assertSee('Wrong item')
            ->call('decide', $kettle->id, false)->assertSee('Declined')
            ->call('decide', $scale->id, true)->assertSee('Approved, being paid');
        $this->assertSame(RefundStatus::Rejected, $kettle->refresh()->status);
    }

    public function test_staff_read_a_conversation(): void
    {
        $conversation = User::factory()->create()->conversations()->create();
        $conversation->handOff('Wants a <b>person</b>');
        $conversation->messages()->create([
            'role' => 'user', 'status' => 'done', 'segments' => [['text' => 'Where is it?', 'sources' => []]],
        ]);
        $reply = $conversation->messages()->create(['role' => 'assistant', 'status' => 'working']);
        $reply->toolCalls()->create([
            'name' => 'get_order', 'input' => ['order_number' => 'NB-1'], 'output' => [], 'is_error' => false, 'duration_ms' => 12,
        ]);
        $reply->modelRequests()->create([
            'provider' => 'openrouter', 'model' => 'mistralai/mistral-5-flash', 'stop_reason' => 'error', 'error' => 'Overloaded.', 'duration_ms' => 34,
        ]);
        $reply->modelRequests()->create([
            'provider' => 'replicate', 'model' => 'openai/gpt-5.6-luna', 'stop_reason' => 'stop', 'cost_microusd' => 1600, 'duration_ms' => 56,
        ]);

        $page = $this->actingAs(User::factory()->staff()->create())->get("/staff/conversations/{$conversation->id}")
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSeeText('1 × mistralai/mistral-5-flash, 1 × openai/gpt-5.6-luna, 0.1 s, $0.0016')
            ->assertSeeText('openrouter Overloaded. 34 ms')->assertDontSee('56 ms')
            ->assertSee('Where is it?')->assertSee('get_order')->assertSee('12 ms')->assertSee('Wants a <b>person</b>');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'whitespace-pre-line'), 'an unfinished answer is an empty bubble');

        foreach (['abc', '99999999999999999999'] as $id) {
            $this->get("/staff/conversations/{$id}")->assertNotFound();
        }
    }

    public function test_staff_close_a_hand_off(): void
    {
        $this->freezeSecond();
        $customer = User::factory()->create();
        $waiting = $customer->conversations()->create();
        $waiting->handOff('Broken grinder.');
        $newer = $customer->conversations()->create();
        $newer->messages()->create(['role' => 'assistant', 'status' => 'working']);
        $answered = "/staff/conversations/{$waiting->id}/answered";

        $this->actingAs($customer)->post($answered)->assertForbidden();
        $this->actingAs(User::factory()->staff()->create())->get('/staff/conversations')
            ->assertSeeInOrder(["/staff/conversations/{$waiting->id}", "/staff/conversations/{$newer->id}"]);
        $reply = $waiting->messages()->create(['role' => 'assistant', 'status' => 'working']);

        $this->travel(1)->minutes();
        $page = ['opened_at' => now()->timestamp];
        $this->get("/staff/conversations/{$waiting->id}")->assertSee($customer->email)
            ->assertSee('Mark as answered')->assertSee($page['opened_at']);
        $this->post($answered, $page)->assertRedirect();
        $this->assertNotNull($waiting->refresh()->handed_off_at);

        $this->travel(1)->minutes();
        $reply->update(['status' => 'done']);
        $this->post($answered, $page);
        $this->assertNotNull($waiting->refresh()->handed_off_at);

        $this->travel(1)->minutes();
        $page = ['opened_at' => now()->timestamp];
        $this->post($answered, $page);
        $this->post($answered, $page)->assertRedirect();
        $this->get("/staff/conversations/{$waiting->id}")->assertDontSee('Broken grinder.');
        $this->assertSame(['reason' => 'Broken grinder.'], AuditEntry::where('action', 'conversation.answered')->sole()->data);

        $waiting->handOff('Broken grinder.');
        $this->get("/staff/conversations/{$waiting->id}")->assertSee('Broken grinder.')->assertSee('Mark as answered');
    }

    public function test_a_customer_cannot_call_the_approval_action(): void
    {
        $order = Order::factory()->create();
        $refund = $order->refunds()->create([
            'idempotency_key' => fake()->uuid(), 'status' => 'pending', 'reason' => 'damaged', 'amount_cents' => 4500,
        ]);

        Livewire::actingAs($order->user)->test(RefundQueue::class)->call('decide', $refund->id, true)->assertForbidden();
        $this->assertDatabaseHas('refunds', ['id' => $refund->id, 'status' => 'pending']);
    }

    public function test_articles_can_be_edited_and_hidden(): void
    {
        $article = Article::create(['slug' => 'a', 'title' => 'Old', 'body' => "<script>x</script>\n\n**bold**"]);
        $this->get('/help/a')->assertSee('<strong>bold</strong>', false)->assertDontSee('<script>x', false);

        Livewire::actingAs(User::factory()->staff()->create())->test(Articles::class)
            ->call('edit', $article->id)->set('title', '')->set('body', '')->call('save')->assertHasErrors(['title', 'body'])
            ->call('cancel')->assertHasNoErrors()
            ->call('edit', $article->id)->set('title', 'New')->set('published', false)->call('save')
            ->assertHasNoErrors()->assertSee('New')->assertSee('Updating');

        $this->get('/help/a')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs(User::factory()->create())->get('/help/a')->assertNotFound();
        $this->assertDatabaseHas('audit_log', ['action' => 'article.updated', 'subject' => "article:{$article->id}"]);
    }

    public function test_long_lists_are_cut(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        for ($i = 101; $i <= 131; $i++) {
            $article = Article::create(['slug' => "a{$i}", 'title' => "Article {$i}", 'body' => 'x']);
        }
        $articles = Livewire::test(Articles::class)->assertSee('Article 130')->assertDontSee('Article 131')
            ->call('nextPage')->assertSee('Article 131')->assertDontSee('Article 130')
            ->call('edit', $article->id)->call('cancel')->assertSee('Article 131')
            ->call('edit', $article->id)->set('body', 'y')->call('save')->assertSee('Article 131');
        $this->assertSame(1, substr_count($articles->html(), 'wire:poll'));

        $customer = User::factory()->create();
        $orders = Order::factory()->count(51)->for($customer)->sequence(fn ($sequence) => [
            'number' => 'NB-'.(200 + $sequence->index),
            'placed_at' => now()->subDays(60 - $sequence->index),
        ])->create();
        $orders->each(fn (Order $order) => app(Refunds::class)->request($customer, $order->number, ['SCALE' => 1], RefundReason::Damaged));
        Livewire::test(RefundQueue::class)->assertSee('NB-200')->assertSee('NB-249')->assertDontSee('NB-250')
            ->call('decide', Refund::oldest('id')->value('id'), false)->assertSee('NB-250');
        Livewire::actingAs($customer)->test(Chat::class)->assertSee('NB-250')->assertSee('NB-241')->assertDontSee('NB-240');
    }

    public function test_two_people_cannot_overwrite_each_others_article(): void
    {
        $article = Article::create(['slug' => 'a', 'title' => 'Returns', 'body' => '30 days']);
        $this->actingAs(User::factory()->staff()->create());
        $slow = Livewire::test(Articles::class)->call('edit', $article->id);
        Livewire::test(Articles::class)->call('edit', $article->id)->set('body', '45 days')->call('save')->assertHasNoErrors();

        $slow->set('title', 'How to return')->call('save')->assertHasErrors('body');
        $this->assertSame('45 days', $article->refresh()->body);

        $slow->call('cancel')->call('edit', $article->id)->set('title', 'How to return')->call('save')->assertHasNoErrors();
        $this->assertSame(['How to return', '45 days'], [$article->refresh()->title, $article->body]);

        $slow->call('edit', $article->id);
        Livewire::test(Articles::class)->call('edit', $article->id)->set('published', false)->call('save')->assertHasNoErrors();
        $slow->set('body', '45 days.')->call('save')->assertHasErrors('body');
        $this->assertFalse($article->refresh()->published);
    }
}
