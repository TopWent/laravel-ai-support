<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Jobs\SendRefund;
use App\Livewire\RefundQueue;
use App\Models\AuditEntry;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use App\Refunds\PaymentGateway;
use App\Refunds\RefundRefused;
use App\Refunds\Refunds;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;

    private function request(Order $order, array $quantities, RefundReason $reason = RefundReason::Damaged): Refund
    {
        return app(Refunds::class)->request($order->user, $order->number, $quantities, $reason);
    }

    public function test_the_amount_comes_from_the_order(): void
    {
        $refund = $this->request(Order::factory()->create(), ['KETTLE' => 1, 'SCALE' => 1]);

        $this->assertSame(12500, $refund->amount_cents);
        $this->assertSame(RefundStatus::Pending, $refund->status);
    }

    public function test_the_customer_pays_for_the_label_after_a_change_of_mind(): void
    {
        $order = Order::factory()->create();
        $order->items()->create(['sku' => 'FILTER', 'name' => 'Filter', 'quantity' => 1, 'unit_price_cents' => 800]);

        $this->assertSame(3700, $this->request($order, ['SCALE' => 1], RefundReason::ChangedMind)->amount_cents);
        $this->assertThrows(
            fn () => $this->request($order, ['FILTER' => 1], RefundReason::ChangedMind),
            RefundRefused::class,
            'Nothing is left to refund',
        );
    }

    public static function refusedRequests(): array
    {
        return [
            'not delivered' => [['status' => OrderStatus::Shipped], ['KETTLE' => 1], 'has not been delivered yet'],
            'too late' => [['delivered_at' => '-31 days'], ['KETTLE' => 1], 'more than 30 days ago'],
            'more than was bought' => [[], ['KETTLE' => 3], 'Only 2 of Gooseneck kettle'],
            'negative quantity' => [[], ['KETTLE' => -1], 'Only 2 of Gooseneck kettle'],
            'unknown item' => [[], ['TV' => 1], 'has no item TV'],
            'no items' => [[], [], 'at least one item'],
        ];
    }

    #[DataProvider('refusedRequests')]
    public function test_it_refuses(array $order, array $quantities, string $reason): void
    {
        $order = Order::factory()->create($order);

        $this->assertThrows(fn () => $this->request($order, $quantities), RefundRefused::class, $reason);
        $this->assertDatabaseEmpty('refunds');
    }

    public function test_the_window_ends_with_the_thirtieth_day_in_new_york(): void
    {
        $order = Order::factory()->create(['delivered_at' => '2026-01-02 03:00']);
        $this->travelTo('2026-02-01 04:59');
        $this->request($order, ['KETTLE' => 1]);

        $this->travelTo('2026-02-01 05:00');
        $this->assertThrows(fn () => $this->request($order, ['KETTLE' => 1]), RefundRefused::class);
    }

    public function test_an_item_is_refunded_only_once(): void
    {
        $order = Order::factory()->create();
        $first = $this->request($order, ['KETTLE' => 1]);
        $this->request($order, ['KETTLE' => 1]);
        $this->assertThrows(fn () => $this->request($order, ['KETTLE' => 1]), RefundRefused::class, 'already requested');

        app(Refunds::class)->reject(User::factory()->staff()->create(), $first);
        $this->request($order, ['KETTLE' => 1]);
        $this->assertDatabaseCount('refunds', 3);
    }

    public function test_similar_skus_are_different_items(): void
    {
        $order = Order::factory()->create();
        $order->items()->createMany([
            ['sku' => '0100', 'name' => 'Filter', 'quantity' => 2, 'unit_price_cents' => 900],
            ['sku' => '100', 'name' => 'Brush', 'quantity' => 2, 'unit_price_cents' => 500],
        ]);
        $this->assertSame(500, $this->request($order, ['100' => 1])->amount_cents);

        $this->modelReplies(self::toolCall('request_refund', [
            'order_number' => $order->number,
            'items' => [['sku' => '100', 'quantity' => 1], ['sku' => '0100', 'quantity' => 1]],
            'reason' => 'damaged',
        ]), self::say('Sent for review.'));
        $this->ask('One of each is bent', $order->user->conversations()->create());

        $this->assertSame([500, 1400], Refund::orderBy('id')->pluck('amount_cents')->all());
    }

    public function test_only_staff_decide_and_not_about_themselves(): void
    {
        $order = Order::factory()->create();
        $refund = $this->request($order, ['SCALE' => 1]);
        $this->assertThrows(fn () => app(Refunds::class)->approve($order->user, $refund), AuthorizationException::class);

        $staff = User::factory()->staff()->create();
        $own = $this->request(Order::factory()->for($staff)->create(), ['SCALE' => 1]);
        $this->assertThrows(fn () => app(Refunds::class)->approve($staff, $own), AuthorizationException::class);

        $this->assertSame(2, Refund::where('status', RefundStatus::Pending)->count());
    }

    public function test_a_refund_is_decided_once(): void
    {
        Queue::fake();
        $staff = User::factory()->staff()->create();
        $refund = $this->request(Order::factory()->create(), ['SCALE' => 1]);
        $openInAnotherTab = Refund::findOrFail($refund->id);

        app(Refunds::class)->reject($staff, $refund);

        $this->assertThrows(fn () => app(Refunds::class)->approve($staff, $openInAnotherTab), RefundRefused::class);
        Queue::assertNothingPushed();
    }

    public function test_an_approval_is_not_saved_without_its_job(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'missing']);
        $refund = $this->request(Order::factory()->create(), ['SCALE' => 1]);

        $this->assertThrows(fn () => app(Refunds::class)->approve(User::factory()->staff()->create(), $refund), QueryException::class);
        $this->assertSame(RefundStatus::Pending, $refund->refresh()->status);
    }

    public function test_money_is_sent_once_when_the_answer_is_lost(): void
    {
        Queue::fake();
        $gateway = new class implements PaymentGateway
        {
            public array $paid = [];

            public int $calls = 0;

            public function refund(string $idempotencyKey, string $orderNumber, int $amountCents): string
            {
                $this->paid[$idempotencyKey] = $amountCents;
                if (++$this->calls === 1) {
                    throw new RuntimeException('timeout');
                }

                return 'ref_1';
            }
        };
        $this->app->instance(PaymentGateway::class, $gateway);
        $refund = $this->request(Order::factory()->create(), ['SCALE' => 1]);
        $staff = User::factory()->staff()->create();
        app(Refunds::class)->approve($staff, $refund);

        $job = new SendRefund($refund->id);
        $this->assertThrows(fn () => $job->handle($gateway), RuntimeException::class);
        $this->assertSame(RefundStatus::Approved, $refund->refresh()->status);
        $job->handle($gateway);
        $job->handle($gateway);

        $this->assertSame([$refund->idempotency_key => 4500], $gateway->paid);
        $this->assertSame(2, $gateway->calls);
        $this->assertSame(RefundStatus::Completed, $refund->refresh()->status);
        $this->assertEquals([
            [$refund->order->user_id, 'refund.requested', ['amount_cents' => 4500, 'via_assistant' => false]],
            [$staff->id, 'refund.approved', []],
            [null, 'refund.completed', ['reference' => 'ref_1']],
        ], AuditEntry::orderBy('id')->get()->map(fn (AuditEntry $e) => [$e->user_id, $e->action, $e->data])->all());
    }

    public function test_staff_can_pay_again_when_the_payment_failed(): void
    {
        Queue::fake();
        $staff = User::factory()->staff()->create();
        $order = Order::factory()->create();
        $refund = $this->request($order, ['SCALE' => 1]);
        app(Refunds::class)->approve($staff, $refund);
        (new SendRefund($refund->id))->failed();

        $this->assertThrows(fn () => $this->request($order, ['SCALE' => 1]), RefundRefused::class, 'already requested');
        $this->assertThrows(fn () => app(Refunds::class)->reject($staff, $refund), RefundRefused::class);
        Livewire::actingAs($staff)->test(RefundQueue::class)->assertSee('Payment failed')->assertDontSee('Decline')
            ->call('decide', $refund->id, true)->assertSee('Approved, being paid');
        Queue::assertPushed(SendRefund::class, 2);

        $this->app->call([new SendRefund($refund->id), 'handle']);
        (new SendRefund($refund->id))->failed();
        $this->assertSame(RefundStatus::Completed, $refund->refresh()->status);
        $this->assertSame(
            ['refund.requested', 'refund.approved', 'refund.payment_failed', 'refund.approved', 'refund.completed'],
            AuditEntry::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_the_audit_log_cannot_be_rewritten(): void
    {
        $this->request(Order::factory()->create(), ['SCALE' => 1]);

        foreach (['UPDATE audit_log SET action = \'x\'', 'DELETE FROM audit_log', 'TRUNCATE audit_log'] as $sql) {
            $this->assertThrows(
                fn () => DB::transaction(fn () => DB::statement($sql)),
                QueryException::class,
                'append-only',
            );
        }
    }
}
