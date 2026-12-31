<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\Billing\PlanGate;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level plan gate (M9, contracts/billing.md "EnsurePlanAllows
 * middleware/policy layer"). Attach as `plan.allows:staff_seats` or
 * `plan.allows:appointment_capacity` on creation routes; the check runs
 * before the action and 403 PLAN_LIMITED comes from the shared exception
 * rendering in bootstrap/app.php. Create-time checks inside controllers use
 * PlanGate::assert() directly.
 *
 * Registered as the `plan.allows` alias (bootstrap/app.php).
 */
final class EnsurePlanAllows
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $capability): Response
    {
        $tenant = Tenant::query()->findOrFail(TenantContext::requiredId());

        PlanGate::assert($tenant, $capability);

        return $next($request);
    }
}
