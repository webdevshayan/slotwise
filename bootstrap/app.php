<?php

use App\Exceptions\PlanLimitedException;
use App\Http\Middleware\EnsureOwnerRole;
use App\Http\Middleware\EnsurePlanAllows;
use App\Http\Middleware\ResolveTenantFromSlug;
use App\Http\Middleware\SetTenantContext;
use App\Http\Responses\ErrorEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant.context' => SetTenantContext::class,
            'tenant.slug' => ResolveTenantFromSlug::class,
            'role.owner' => EnsureOwnerRole::class,
            'plan.allows' => EnsurePlanAllows::class,
        ]);

        // Stripe's signature is the webhook's only auth (contracts/billing.md):
        // no CSRF token, no session for this exact path.
        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
        ]);

        // Tenancy context must exist BEFORE route model bindings resolve —
        // otherwise tenant-owned models would resolve (and throw) unscoped.
        // Contract order: auth → SetTenantContext (contracts/tenancy.md).
        $middleware->priority([
            Authenticate::class,
            SetTenantContext::class,
            ResolveTenantFromSlug::class,
            SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // JSON error envelope per contracts/api.md. Inertia page flows keep
        // the shared errors bag; only pure-JSON requests get the envelope.
        $exceptions->render(static function (NotFoundHttpException $e, Request $request) {
            return ErrorEnvelope::render($request, 404, 'NOT_FOUND', 'The requested resource could not be found.');
        });

        $exceptions->render(static function (HttpException $e, Request $request) {
            $headers = $e->getHeaders();

            if ($e->getStatusCode() === 429) {
                return ErrorEnvelope::render(
                    $request, 429, 'RATE_LIMITED',
                    'Too many requests — please slow down and try again shortly.',
                    $headers,
                );
            }

            if ($e->getStatusCode() === 403) {
                return ErrorEnvelope::render($request, 403, 'ROLE_FORBIDDEN', $e->getMessage());
            }

            return null;
        });

        $exceptions->render(static function (PlanLimitedException $e, Request $request) {
            // Plan gating 403s carry their own machine code (contracts/api.md:
            // PLAN_LIMITED), distinct from ROLE_FORBIDDEN.
            return ErrorEnvelope::render($request, 403, 'PLAN_LIMITED', $e->getMessage());
        });

        $exceptions->render(static function (AuthenticationException $e, Request $request) {
            return ErrorEnvelope::render($request, 401, 'UNAUTHENTICATED', 'Authentication required.');
        });

        $exceptions->render(static function (ValidationException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => $e->getMessage(),
                'code' => 'VALIDATION',
                'errors' => $e->errors(),
            ], 422);
        });
    })->create();
