<?php

namespace App\Providers;

use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Cashier\Cashier;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // M9 (contracts/billing.md): the Tenant — not the User — is the
        // Stripe billable; Cashier's subscription owner column follows the
        // configured customer model's foreign key (tenant_id).
        Cashier::useCustomerModel(Tenant::class);
        Cashier::useSubscriptionModel(Subscription::class);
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
