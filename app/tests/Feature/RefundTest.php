<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Jobs\SendRefund;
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
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;

    private function request(Order $order, array $quantities, ?User $customer = null): Refund
    {
        return app(Refunds::class)->request($customer ?? $order->user, $order->number, $quantities, RefundReason::Damaged);
    }

    public function test_the_amount_comes_from_the_order(): void
    {
        $refund = $this->request(Order::factory()->create(), ['KETTLE' => 1, 'SCALE' => 1]);

        $this->assertSame(12500, $refund->amount_cents);
        $this->assertSame(RefundStatus::Pending, $refund->status);
    }

    public static function refusedRequests(): array
    {
        return [
            'not delivered' => [['status' => OrderStatus::Shipped, 'delivered_at' => null], ['KETTLE' => 1]],
            'too late' => [['delivered_at' => '-31 days'], ['KETTLE' => 1]],
            'more than was bought' => [[], ['KETTLE' => 3]],
            'negative quantity' => [[], ['KETTLE' => -1]],
            'unknown item' => [[], ['TV' => 1]],
            'no items' => [[], []],
        ];
    }

    #[DataProvider('refusedRequests')]
    public function test_it_refuses(array $order, array $quantities): void
    {
        $order = Order::factory()->create($order);

        $this->assertThrows(fn () => $this->request($order, $quantities), RefundRefused::class);
        $this->assertDatabaseEmpty('refunds');
    }

    public function test_an_item_is_refunded_only_once(): void
    {
        $order = Order::factory()->create();
        $first = $this->request($order, ['KETTLE' => 1]);
        $this->request($order, ['KETTLE' => 1]);
        $this->assertThrows(fn () => $this->request($order, ['KETTLE' => 1]), RefundRefused::class);

        app(Refunds::class)->reject(User::factory()->staff()->create(), $first);
        $this->request($order, ['KETTLE' => 1]);
        $this->assertDatabaseCount('refunds', 3);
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

    public function test_an_approval_and_its_job_are_saved_together(): void
    {
        config(['queue.default' => 'database']);
        $refund = $this->request(Order::factory()->create(), ['SCALE' => 1]);
        try {
            DB::transaction(function () use ($refund) {
                app(Refunds::class)->approve(User::factory()->staff()->create(), $refund);
                $this->assertDatabaseCount('jobs', 1);
                throw new RuntimeException('the process dies');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(RefundStatus::Pending, $refund->refresh()->status);
        $this->assertDatabaseEmpty('jobs');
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
        app(Refunds::class)->approve(User::factory()->staff()->create(), $refund);

        $job = new SendRefund($refund->id);
        $this->assertThrows(fn () => $job->handle($gateway), RuntimeException::class);
        $this->assertSame(RefundStatus::Approved, $refund->refresh()->status);
        $job->handle($gateway);
        $job->handle($gateway);

        $this->assertSame([$refund->idempotency_key => 4500], $gateway->paid);
        $this->assertSame(2, $gateway->calls);
        $this->assertSame(RefundStatus::Completed, $refund->refresh()->status);
        $this->assertSame(
            ['refund.requested', 'refund.approved', 'refund.completed'],
            AuditEntry::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_the_audit_log_cannot_be_rewritten(): void
    {
        $this->request(Order::factory()->create(), ['SCALE' => 1]);

        foreach (['UPDATE audit_log SET action = \'x\'', 'DELETE FROM audit_log'] as $sql) {
            $this->assertThrows(
                fn () => DB::transaction(fn () => DB::statement($sql)),
                QueryException::class,
                'append-only',
            );
        }
    }
}
