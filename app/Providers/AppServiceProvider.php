<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Inertia::setRootView('app');

        RateLimiter::for('auth', static function (Request $request): array {
            return [Limit::perMinute(config()->integer('slotwise.rate_limits.auth'))->by($request->ip())];
        });

        // Outside production, silently-dropped attributes indicate bugs —
        // surface them as exceptions (tests rely on this).
        Model::preventSilentlyDiscardingAttributes(! app()->isProduction());
    }
}
