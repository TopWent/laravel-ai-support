<?php

namespace Tests\Feature;

use App\Enums\RefundReason;
use App\Models\Order;
use App\Refunds\RefundRefused;
use App\Refunds\Refunds;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConcurrentRefundTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        DB::statement('ALTER TABLE IF EXISTS audit_log DISABLE TRIGGER audit_log_append_only');
    }

    protected function afterTruncatingDatabase(): void
    {
        DB::statement('ALTER TABLE audit_log ENABLE TRIGGER audit_log_append_only');
    }

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();
        parent::tearDown();
    }

    public function test_simultaneous_requests_cannot_refund_an_item_twice(): void
    {
        $order = Order::factory()->create();
        DB::disconnect();

        $children = [];
        for ($i = 0; $i < 8; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    app(Refunds::class)->request($order->user, $order->number, ['SCALE' => 1], RefundReason::Damaged);
                    $code = 0;
                } catch (RefundRefused) {
                    $code = 1;
                } catch (\Throwable) {
                    $code = 2;
                }
                // exit() would run PHPUnit's shutdown handlers in the child.
                posix_kill(posix_getpid(), $code === 0 ? SIGUSR1 : ($code === 1 ? SIGUSR2 : SIGKILL));
            }
            $children[] = $pid;
        }
        $results = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $results[] = pcntl_wtermsig($status);
        }

        $this->assertEquals([SIGUSR1 => 1, SIGUSR2 => 7], array_count_values($results));
        $this->assertDatabaseCount('refunds', 1);
    }
}
