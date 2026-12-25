<?php

namespace App\Assistant\Tools;

use App\Models\Conversation;
use App\Models\Message;
use App\Refunds\RefundRefused;
use Illuminate\Support\Benchmark;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Throwable;

abstract class SupportTool implements Tool
{
    private const UNAVAILABLE = ['error' => 'This is temporarily unavailable.'];

    public function __construct(private Message $reply) {}

    abstract public function name(): string;

    abstract protected function rules(): array;

    abstract protected function run(Conversation $conversation, array $input): array;

    public function handle(Request $request): string
    {
        try {
            $output = $this->runAndRecord($request);
        } catch (Throwable $e) {
            // The SDK would send the text of the exception to the model.
            report($e);
            $output = self::UNAVAILABLE;
        }

        return json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function runAndRecord(Request $request): array
    {
        [$output, $ms] = Benchmark::value(fn () => $this->attempt($request));

        $this->reply->toolCalls()->create([
            'name' => $this->name(),
            'input' => $request->all(),
            'output' => $output,
            'is_error' => isset($output['error']),
            'duration_ms' => (int) $ms,
        ]);

        return $output;
    }

    private function attempt(Request $request): array
    {
        try {
            return $this->run($this->reply->conversation, $request->validate($this->rules()));
        } catch (ValidationException $e) {
            return ['error' => 'Invalid input: '.implode(' ', $e->validator->errors()->all())];
        } catch (RefundRefused $e) {
            return ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            return self::UNAVAILABLE;
        }
    }
}
