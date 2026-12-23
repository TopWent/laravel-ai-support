<?php

namespace Tests\Feature;

use App\Jobs\AnswerMessage;
use App\Livewire\Articles;
use App\Livewire\Chat;
use App\Livewire\RefundQueue;
use App\Models\Article;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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

    public function test_login(): void
    {
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_message_is_queued_and_shown(): void
    {
        Queue::fake();
        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', '  Where is my order?  ')->call('send')
            ->assertHasNoErrors()->assertSet('text', '')
            ->assertSee('Where is my order?')->assertSee('Thinking')
            ->set('text', 'Hello?')->call('send')
            ->assertHasErrors('text');

        Queue::assertPushed(AnswerMessage::class, 1);
    }

    public function test_message_limits(): void
    {
        Queue::fake();
        config(['assistant.max_messages_per_minute' => 1]);
        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', '   ')->call('send')->assertHasErrors('text')
            ->set('text', str_repeat('a', 2001))->call('send')->assertHasErrors('text')
            ->set('text', 'Hi')->call('send')->assertHasNoErrors()
            ->set('text', 'Hi')->call('send')->assertSee('Too many messages');
    }

    public function test_model_output_is_not_html(): void
    {
        $this->scriptModel([[self::say('<img src=x onerror=alert(1)> ![x](https://evil.example/?q=secret)')]]);

        Livewire::actingAs(User::factory()->create())->test(Chat::class)
            ->set('text', 'Hi')->call('send')
            ->assertSeeHtml('&lt;img src=x onerror=alert(1)&gt;')
            ->assertDontSeeHtml('<img');
    }

    public function test_staff_approve_a_refund(): void
    {
        $order = Order::factory()->create();
        $this->scriptModel([
            [self::toolCall('request_refund', ['order_number' => $order->number, 'items' => [['sku' => 'SCALE', 'quantity' => 1]], 'reason' => 'damaged'])],
            [self::say('Sent for review.')],
        ]);
        Livewire::actingAs($order->user)->test(Chat::class)->set('text', 'My scale is broken')->call('send')
            ->assertSee('Waiting for review');

        Livewire::actingAs(User::factory()->staff()->create())->test(RefundQueue::class)
            ->assertSee($order->number)->assertSee('$45.00')
            ->call('decide', Refund::sole()->id, true)
            ->assertSee('Nothing to review')->assertSee('Paid');

        Livewire::actingAs($order->user)->test(Chat::class)->assertSee('Paid');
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
            ->call('edit', $article->id)->set('title', 'New')->set('published', false)->call('save')
            ->assertHasNoErrors()->assertSee('New')->assertSee('Updating');

        $this->get('/help/a')->assertNotFound();
        $this->assertDatabaseHas('audit_log', ['action' => 'article.updated', 'subject' => "article:{$article->id}"]);
    }
}
