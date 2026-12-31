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

        /*
         * Booking rate limiters (contracts/api.md): public GETs 60/min/IP,
         * booking 5/min/IP, signed client actions 10/min/IP. Named keys are
         * asserted by the Pest throttling tests.
         */
        RateLimiter::for('public', static function (Request $request): array {
            return [Limit::perMinute(config()->integer('slotwise.rate_limits.public'))->by($request->ip())];
        });

        RateLimiter::for('book', static function (Request $request): array {
            return [Limit::perMinute(config()->integer('slotwise.rate_limits.book'))->by($request->ip())];
        });

        RateLimiter::for('signed', static function (Request $request): array {
            return [Limit::perMinute(config()->integer('slotwise.rate_limits.signed'))->by($request->ip())];
        });

        // Outside production, silently-dropped attributes indicate bugs —
        // surface them as exceptions (tests rely on this).
        Model::preventSilentlyDiscardingAttributes(! app()->isProduction());
    }
}
