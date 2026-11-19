<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // API docs (/docs/api) are the contract with hr-front: open everywhere except production (agreed F1).
        Gate::define('viewApiDocs', fn (mixed $user = null): bool => ! $this->app->isProduction());
    }
}
