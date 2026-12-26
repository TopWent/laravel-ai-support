<?php

namespace App\Assistant;

use App\Models\Message;
use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use LogicException;
use Throwable;

class CheckReply
{
    public function __construct(private Message $reply) {}

    /** Saves every request to a model and moves on to the next provider when the answer is of no use. */
    public function handle(PendingStep $step, Closure $next): StepResponse
    {
        $price = config('assistant.usd_per_million_tokens')[$step->model]
            ?? throw new LogicException("Add the price of {$step->model} to config/assistant.php.");
        $request = $this->reply->modelRequests()->make(['provider' => $step->provider, 'model' => $step->model]);
        $start = hrtime(true);

        try {
            $answer = $next($step)->response();
            $request->fill([
                'stop_reason' => $answer->finishReason->value,
                'error' => $this->isUseful($answer) ? null : "{$step->model} gave no answer ({$answer->finishReason->value}).",
                'input_tokens' => $answer->usage->inputTokens,
                'output_tokens' => $answer->usage->outputTokens,
                'cost_microusd' => $this->cost($answer, $price),
            ]);
        } catch (Throwable $e) {
            report($e);
            if ($e instanceof FailoverableException) {
                Cache::put("provider-down:{$step->provider}", true, 60);
            }
            $request->fill([
                'stop_reason' => ($this->isRefusal($e) ? FinishReason::ContentFilter : FinishReason::Error)->value,
                'error' => $e->getMessage(),
            ]);

            throw $this->failure($e->getMessage(), $e);
        } finally {
            $request->fill(['duration_ms' => intdiv(hrtime(true) - $start, 1_000_000)])->save();
        }

        return $request->error === null ? $answer : throw $this->failure($request->error);
    }

    private function failure(string $error, ?Throwable $e = null): AiException
    {
        $refundRequested = $this->reply->toolCalls()->where(['name' => 'request_refund', 'is_error' => false])->exists();

        // The next provider starts over and could request the refund a second time.
        return $refundRequested ? new AiException($error, previous: $e) : new ProviderFailed($error, previous: $e);
    }

    private function isUseful(StepResponse $answer): bool
    {
        return match ($answer->finishReason) {
            FinishReason::Stop => $answer->toolCalls === []
                && str($answer->text)->replaceMatches('/\[.*?\]/', '')->isMatch('/[\pL\pN]/u'),
            FinishReason::ToolCalls => $answer->toolCalls !== [],
            default => false,
        };
    }

    private function isRefusal(Throwable $e): bool
    {
        // When the refusal comes inside a reply with status 200, the SDK keeps only its code.
        if (! $e instanceof RequestException) {
            return str_starts_with($e->getMessage(), 'OpenRouter Error: [403]');
        }
        $details = $e->response->json('error.metadata');

        return isset($details['flagged_input'])
            || in_array($details['error_type'] ?? null, ['content_policy_violation', 'refusal'], true);
    }

    private function cost(StepResponse $answer, array $price): int
    {
        $usd = $answer->raw?->json('usage.cost')
            ?? ($answer->usage->inputTokens * $price['input'] + $answer->usage->outputTokens * $price['output']) / 1_000_000;

        return (int) round($usd * 1_000_000);
    }
}
