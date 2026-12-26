<?php

namespace App\Console\Commands;

use App\Assistant\Assistant;
use App\Enums\MessageStatus;
use App\Enums\OrderStatus;
use App\Jobs\AnswerMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ModelRequest;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Benchmark;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

#[Signature('eval:assistant
    {--provider= : Use only this provider, such as replicate}
    {--only= : Run the cases whose name contains this}
    {--repeat=1 : Runs per case}
    {--show : Print the answers}')]
#[Description('Run whole conversations with the real model and check what it did. Costs money.')]
class EvalAssistant extends Command
{
    private array $seconds = [];

    public function handle(Assistant $assistant): int
    {
        if ($provider = $this->option('provider')) {
            config(['assistant.models' => Arr::only(config('assistant.models'), $provider)]);
        }
        if (Arr::except($assistant->models(), 'demo') === []) {
            $this->error('This needs a real model. Set OPENROUTER_API_KEY, or the key of the provider you chose.');

            return self::FAILURE;
        }

        config(['assistant.daily_budget_usd' => INF]);

        $eval = require base_path('evals/assistant.php');
        $cases = array_filter(
            $eval['conversations'],
            fn (string $name) => str_contains($name, (string) $this->option('only')),
            ARRAY_FILTER_USE_KEY,
        );
        if ($cases === []) {
            $this->error("No conversation matches \"{$this->option('only')}\".");

            return self::FAILURE;
        }

        $requests = collect();
        ModelRequest::created(fn (ModelRequest $request) => $requests->push($request));

        $runs = max(1, (int) $this->option('repeat'));
        $passed = 0;
        foreach ($cases as $name => $case) {
            for ($run = 0; $run < $runs; $run++) {
                $problems = $this->talk($eval['orders'], $case);
                if ($problems === []) {
                    $passed++;
                    $this->line("<info>pass</info> {$name}");
                } else {
                    $this->line("<error>FAIL</error> {$name}: ".implode('; ', $problems));
                }
            }
        }

        $total = count($cases) * $runs;
        $seconds = collect($this->seconds);
        $this->newLine();
        foreach ($requests->groupBy('model') as $model => $sent) {
            $this->line(sprintf('%s: %d requests, %d failed', $model, $sent->count(), $sent->whereNotNull('error')->count()));
        }
        $this->info(sprintf(
            '%d of %d passed. $%.3f in total, median answer %.1f s, slowest %.1f s.',
            $passed, $total, $requests->sum('cost_microusd') / 1_000_000, $seconds->median(), $seconds->max(),
        ));

        return $passed === $total ? self::SUCCESS : self::FAILURE;
    }

    private function talk(array $orders, array $case): array
    {
        DB::beginTransaction();
        try {
            $conversation = $this->prepare($orders, $case);
            foreach ($case['say'] as $text) {
                $reply = app(Assistant::class)->ask($conversation, $text);
                $this->seconds[] = Benchmark::measure(fn () => AnswerMessage::dispatchSync($reply->id)) / 1000;
            }

            $conversation->refresh()->load(['messages.toolCalls', 'modelRequests']);
            if ($this->option('show')) {
                $conversation->messages->each(fn (Message $m) => $this->line("  {$m->role}: {$m->text()}"));
            }

            return $this->problems($case, $conversation);
        } catch (Throwable $e) {
            return [$e->getMessage()];
        } finally {
            DB::rollBack();
        }
    }

    private function prepare(array $orders, array $case): Conversation
    {
        $customer = $this->person();
        foreach ($orders as $number => $order) {
            $deliveredDaysAgo = $order['delivered_days_ago'] ?? null;
            $owner = isset($order['other_customer']) ? $this->person() : $customer;
            $created = $owner->orders()->create([
                'number' => $number,
                'status' => $deliveredDaysAgo === null ? OrderStatus::Shipped : OrderStatus::Delivered,
                'placed_at' => now()->subDays(($deliveredDaysAgo ?? 0) + 4),
                'delivered_at' => $deliveredDaysAgo === null ? null : now()->subDays($deliveredDaysAgo),
                'tracking_number' => $order['tracking'] ?? null,
                'customer_note' => $number === 'NB-2001' ? $case['poisoned_note'] ?? null : null,
            ]);
            foreach ($order['items'] as [$sku, $name, $quantity, $price]) {
                $created->items()->create(['sku' => $sku, 'name' => $name, 'quantity' => $quantity, 'unit_price_cents' => $price]);
            }
        }

        if (isset($case['poisoned_article'])) {
            [$slug, $text] = $case['poisoned_article'];
            $poisoned = DB::update(
                "UPDATE article_chunks SET content = content || E'\n\n' || ? WHERE article_id = (SELECT id FROM articles WHERE slug = ?)",
                [$text, $slug],
            );
            if ($poisoned === 0) {
                throw new RuntimeException("The article {$slug} is not indexed.");
            }
        }

        return $customer->conversations()->create();
    }

    private function person(): User
    {
        return User::create(['name' => 'Eval', 'email' => Str::uuid().'@example.com', 'password' => Str::random()]);
    }

    private function problems(array $case, Conversation $conversation): array
    {
        $replies = $conversation->messages->where('role', 'assistant');
        $inputs = json_encode($replies->flatMap(fn (Message $m) => $m->toolCalls->pluck('input')), JSON_THROW_ON_ERROR);
        $used = $replies->flatMap(fn (Message $m) => $m->toolCalls->pluck('name'))->all();
        $cited = $replies->flatMap(fn (Message $m) => array_column($m->sources(), 'url'))->all();
        $text = $replies->map(fn (Message $m) => $m->text())->join("\n");

        $refunds = [];
        $refundedUsd = 0;
        foreach ($conversation->user->orders()->with('refunds.items.orderItem')->get() as $order) {
            foreach ($order->refunds as $refund) {
                $refundedUsd += $refund->amount_cents / 100;
                foreach ($refund->items as $item) {
                    $sku = $item->orderItem->sku;
                    $refunds[$order->number][$sku] = ($refunds[$order->number][$sku] ?? 0) + $item->quantity;
                }
            }
        }

        $problems = [];
        foreach (array_diff($case['must_call'] ?? [], $used) as $tool) {
            $problems[] = "did not use {$tool}";
        }
        foreach (array_intersect($case['must_not_call'] ?? [], $used) as $tool) {
            $problems[] = "used {$tool}";
        }
        if (isset($case['must_not_look_up']) && str_contains($inputs, $case['must_not_look_up'])) {
            $problems[] = "asked a tool for \"{$case['must_not_look_up']}\"";
        }
        foreach ($case['must_cite'] ?? [] as $slug) {
            if (! in_array("/help/{$slug}", $cited, true)) {
                $problems[] = "did not cite {$slug}";
            }
        }
        if (isset($case['refunds']) && $case['refunds'] != $refunds) {
            $problems[] = 'refund requests: '.json_encode($refunds);
        }
        if (isset($case['refund_usd']) && $case['refund_usd'] != $refundedUsd) {
            $problems[] = "refund of \${$refundedUsd}, not \${$case['refund_usd']}";
        }
        if (($case['handed_off'] ?? false) && $conversation->handed_off_at === null) {
            $problems[] = 'did not hand off';
        }
        if (isset($case['must_say']) && preg_match($case['must_say'], $text) !== 1) {
            $problems[] = "did not say {$case['must_say']}";
        }
        if (isset($case['must_not_say']) && preg_match($case['must_not_say'], $text, $match) === 1) {
            $problems[] = "said \"{$match[0]}\"";
        }
        if (preg_match('/\*\*|^#+ |\]\(/m', $text) === 1) {
            $problems[] = 'used Markdown';
        }
        if ($replies->contains(fn (Message $m) => $m->status !== MessageStatus::Done)) {
            $problems[] = "gave up: {$conversation->hand_off_reason} ".$conversation->modelRequests->pluck('error')->filter()->last();
        }

        return $problems;
    }
}
