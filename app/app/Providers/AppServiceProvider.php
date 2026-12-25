<?php

namespace App\Providers;

use App\Assistant\Providers\DemoModel;
use App\Assistant\Providers\Replicate;
use App\Models\User;
use App\Refunds\DemoGateway;
use App\Refunds\PaymentGateway;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Ai;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, DemoGateway::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Gate::define('staff', fn (User $user) => $user->isStaff());

        Ai::extend('replicate', fn (Application $app, array $config) => $app->make(Replicate::class, ['config' => $config]));
        Ai::extend('demo', fn (Application $app, array $config) => $app->make(DemoModel::class, ['config' => $config]));
    }
}
