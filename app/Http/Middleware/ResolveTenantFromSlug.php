<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public-route tenancy resolution: slug route param → tenants.slug
 * (contracts/tenancy.md). Unknown slug → 404 and the context stays empty —
 * there is no fallback to unscoped access.
 */
final class ResolveTenantFromSlug
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $parameter = 'slug'): Response
    {
        $slug = $request->route($parameter);

        if (! is_string($slug) || $slug === '') {
            abort(404);
        }

        $tenant = Tenant::query()->where('slug', $slug)->first();

        if ($tenant === null) {
            abort(404);
        }

        TenantContext::set($tenant->id);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        TenantContext::forget();
    }
}
