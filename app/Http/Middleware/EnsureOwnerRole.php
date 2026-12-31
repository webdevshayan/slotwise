<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 403 ROLE_FORBIDDEN is reserved for same-tenant role violations
 * (contracts/tenancy.md) — this middleware is the only source of it on the
 * routes it guards. Tenant mismatches never reach it: the tenant scope
 * filters those rows out first.
 */
final class EnsureOwnerRole
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->role !== UserRole::Owner) {
            abort(403, 'This area is limited to tenant owners.');
        }

        return $next($request);
    }
}
