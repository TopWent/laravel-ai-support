<?php

namespace App\Providers;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Assistant\ClaudeClient;
use App\Assistant\DemoModel;
use App\Assistant\ModelClient;
use App\Assistant\Toolbox;
use App\Assistant\Tools\GetOrder;
use App\Assistant\Tools\HandOff;
use App\Assistant\Tools\ListOrders;
use App\Assistant\Tools\RequestRefund;
use App\Assistant\Tools\SearchHelp;
use App\Models\User;
use App\Refunds\DemoGateway;
use App\Refunds\PaymentGateway;
use App\Search\Embedder;
use App\Search\HelpSearch;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, DemoGateway::class);

        $this->app->bind(ModelClient::class, function () {
            $key = config('assistant.api_key');
            if (! $key && config('app.demo')) {
                return new DemoModel;
            }

            $model = config('assistant.model');
            if (! isset(config('assistant.usd_per_million_tokens')[$model])) {
                throw new LogicException("Add the price of {$model} to config/assistant.php.");
            }

            return new ClaudeClient(
                new Client(apiKey: $key, requestOptions: RequestOptions::with(timeout: 60, maxRetries: 2)),
                $model,
                config('assistant.effort'),
            );
        });

        $this->app->bind(Toolbox::class, fn (Application $app) => new Toolbox([
            $app->make(SearchHelp::class),
            $app->make(ListOrders::class),
            $app->make(GetOrder::class),
            $app->make(RequestRefund::class),
            $app->make(HandOff::class),
        ]));

        $this->app->bind(HelpSearch::class, fn () => new HelpSearch(
            new Embedder(config('assistant.embeddings_url')),
            config('assistant.min_similarity'),
        ));
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Gate::define('staff', fn (User $user) => $user->isStaff());
    }
}
