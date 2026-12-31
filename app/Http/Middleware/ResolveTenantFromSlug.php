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
        // Normal routes carry the slug param; the tenant-page fallback route
        // has no parameters, so the slug comes from the request path.
        $routeSlug = $request->route($parameter);

        if (is_string($routeSlug) && $routeSlug !== '') {
            $slug = $routeSlug;
        } else {
            $pathSlug = strtok($request->path(), '/');

            if ($pathSlug === false) {
                abort(404);
            }

            $slug = $pathSlug;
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
