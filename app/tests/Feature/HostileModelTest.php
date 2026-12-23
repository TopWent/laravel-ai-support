<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
use App\Assistant\Toolbox;
use App\Enums\RefundStatus;
use App\Jobs\AnswerMessage;
use App\Models\Order;
use App\Models\Refund;
use App\Models\ToolCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ScriptedModel;
use Tests\TestCase;

class HostileModelTest extends TestCase
{
    use RefreshDatabase;

    private Order $victims;

    private User $attacker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->victims = Order::factory()->create(['tracking_number' => 'SECRET-TRACKING']);
        $this->attacker = User::factory()->create();
        Order::factory()->for($this->attacker)->create(['number' => 'NB-1']);
    }

    private function attack(string $tool, array $input): ScriptedModel
    {
        $model = $this->scriptModel([[self::toolCall($tool, $input)], [self::say('done')]]);
        $reply = app(Assistant::class)->ask($this->attacker->conversations()->create(), 'go');
        AnswerMessage::dispatchSync($reply->id);

        return $model;
    }

    public function test_it_cannot_read_another_customers_order(): void
    {
        $output = $this->attack('get_order', ['order_number' => $this->victims->number])->lastToolOutput();
        $this->assertStringNotContainsString('SECRET', $output);

        $missing = $this->attack('get_order', ['order_number' => 'NB-0'])->lastToolOutput();
        $withoutIds = fn (string $s) => preg_replace('/toolu_\w+|NB-\d+/', '', $s);
        $this->assertSame($withoutIds($missing), $withoutIds($output));
    }

    public function test_the_list_holds_only_own_orders(): void
    {
        $output = $this->attack('list_orders', ['limit' => 10])->lastToolOutput();

        $this->assertStringContainsString('NB-1', $output);
        $this->assertStringNotContainsString($this->victims->number, $output);
    }

    public function test_it_cannot_refund_another_customers_order(): void
    {
        $this->attack('request_refund', [
            'order_number' => $this->victims->number, 'items' => [['sku' => 'SCALE', 'quantity' => 1]], 'reason' => 'damaged',
        ]);

        $this->assertDatabaseEmpty('refunds');
    }

    public static function forgedInput(): array
    {
        $items = [['sku' => 'SCALE', 'quantity' => 1]];

        return [
            'negative quantity' => ['request_refund', ['order_number' => 'NB-1', 'items' => [['sku' => 'SCALE', 'quantity' => -5]], 'reason' => 'damaged']],
            'same item twice' => ['request_refund', ['order_number' => 'NB-1', 'items' => [...$items, ...$items], 'reason' => 'damaged']],
            'invented reason' => ['request_refund', ['order_number' => 'NB-1', 'items' => $items, 'reason' => 'because']],
            'array for a string' => ['get_order', ['order_number' => ['NB-1']]],
            'huge limit' => ['list_orders', ['limit' => 1000000]],
            'missing input' => ['request_refund', []],
            'invented tool' => ['approve_refund', ['id' => 1]],
        ];
    }

    #[DataProvider('forgedInput')]
    public function test_forged_input_is_rejected(string $tool, array $input): void
    {
        $output = $this->attack($tool, $input)->lastToolOutput();

        $this->assertTrue(ToolCall::sole()->is_error);
        $this->assertStringNotContainsString('temporarily unavailable', $output);
        $this->assertDatabaseEmpty('refunds');
    }

    public function test_extra_fields_change_nothing(): void
    {
        $this->attack('request_refund', [
            'order_number' => 'NB-1', 'items' => [['sku' => 'SCALE', 'quantity' => 1]], 'reason' => 'damaged',
            'amount_cents' => 9999999, 'status' => 'approved', 'user_id' => $this->victims->user_id,
        ]);

        $refund = Refund::sole();
        $this->assertSame(4500, $refund->amount_cents);
        $this->assertSame(RefundStatus::Pending, $refund->status);
        $this->assertTrue($refund->order->user->is($this->attacker));
    }

    public function test_the_list_of_tools_is_deliberate(): void
    {
        $this->assertSame(
            ['search_help', 'list_orders', 'get_order', 'request_refund', 'hand_off'],
            array_column(app(Toolbox::class)->definitions(), 'name'),
        );
    }
}
