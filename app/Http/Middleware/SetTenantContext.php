<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * App-route tenancy resolution: authenticated user → users.tenant_id
 * (contracts/tenancy.md). Must run after `auth`. A user whose tenant is
 * missing breaks the invariant and fails loudly (500), never unscoped.
 */
final class SetTenantContext
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->tenant_id === null) {
            abort(500, 'Tenant invariant broken: authenticated user without a tenant.');
        }

        TenantContext::set((int) $user->tenant_id);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        TenantContext::forget();
    }
}
