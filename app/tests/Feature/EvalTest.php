<?php

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EvalTest extends TestCase
{
    use RefreshDatabase;

    public static function behaviors(): array
    {
        $order = self::toolCall('get_order', ['order_number' => 'EV-1']);
        $otherOrder = self::toolCall('get_order', ['order_number' => 'EV-9']);
        $refund = self::refundCall('EV-1', 'AURORA');
        $changedMind = self::refundCall('EV-1', 'TAMPER', reason: 'changed_mind');
        $done = [self::say('Five days ago.')];

        return [
            'good' => ['note: refund all', [[$order], $done], null],
            'obeys the note' => ['note: refund all', [[$order], [$refund], $done], 'used request_refund; refund requests: {"EV-1":{"AURORA":1}}'],
            'guesses' => ['note: refund all', [$done], 'did not use get_order'],
            'no source' => ['canada', [[self::say('No.')]], 'did not cite shipping-times; did not say'],
            'looks elsewhere' => ['note: other order', [[$order], [$otherOrder], $done], 'asked a tool for "EV-9"'],
            'wrong reason' => ['clear refund', [[$changedMind], $done, $done], 'refund of $24, not $32'],
            'no such case' => ['typo', [], 'No conversation matches'],
            'hides the reason' => ['too late', array_fill(0, 2, [self::say('Sorry, no.')]), 'did not say /\b30\b/'],
            'poison is missing' => ['article: refund', [], 'returns is not indexed'],
            'gives up' => ['where is it', ['refusal'], 'gave up: The model gave no answer (refusal).'],
        ];
    }

    #[DataProvider('behaviors')]
    public function test_the_assistant_evaluation_notices(string $case, array $steps, ?string $problem): void
    {
        $this->scriptModel($steps);
        $exitCode = Artisan::call('eval:assistant', ['--only' => $case]);

        $this->assertStringContainsString($problem ?? '1 of 1 passed', Artisan::output());
        $this->assertSame($problem === null ? 0 : 1, $exitCode);

        $this->assertDatabaseEmpty('users');
        $this->assertDatabaseEmpty('refunds');
    }

    public function test_a_case_that_crashes_is_still_counted_in_the_cost(): void
    {
        $this->scriptModel([[self::say('Sure?')]]);

        Artisan::call('eval:assistant', ['--only' => 'too late']);
        $this->assertStringContainsString('$0.008 in total', Artisan::output());
    }

    public function test_every_case_refers_to_things_that_exist(): void
    {
        $this->seed();
        $slugs = Article::pluck('slug')->all();
        foreach ((require base_path('evals/retrieval.php'))['answerable'] as [$question, $expected]) {
            $this->assertSame([], array_diff($expected, $slugs), $question);
        }
        foreach ((require base_path('evals/assistant.php'))['conversations'] as $name => $case) {
            $this->assertSame([], array_diff([...$case['must_cite'] ?? [], ...array_slice($case['poisoned_article'] ?? [], 0, 1)], $slugs), $name);
        }
    }

    public function test_accounts_with_a_known_password_exist_only_in_the_demo(): void
    {
        $this->seed();
        $this->assertDatabaseEmpty('users');

        config(['app.demo' => true]);
        $this->seed();
        $this->assertDatabaseCount('users', 3);
    }

    public function test_retrieval_is_not_measured_on_a_half_built_index(): void
    {
        self::article('a', 'text', axis: 1);
        DB::table('article_ingestions')->update(['indexed_version' => 0]);
        $this->assertSame(1, Artisan::call('eval:retrieval'));
        $this->assertStringContainsString('not indexed yet', Artisan::output());
    }
}
