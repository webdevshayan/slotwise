<?php

use App\Exceptions\PlanLimitedException;
use App\Exceptions\SlotTakenException;
use App\Exceptions\TransitionInvalidException;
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
use Illuminate\Routing\Exceptions\InvalidSignatureException;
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

        // [booking-routes] Public booking endpoints are stateless: /book has
        // no session auth (rate limit is the abuse control) and the signed
        // appointment actions authenticate via URL signature — CSRF tokens
        // are meaningless for both (signature is unforgeable without the key).
        $middleware->validateCsrfTokens(except: ['*/book', '*/appointments/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // JSON error envelope per contracts/api.md. Inertia page flows keep
        // the shared errors bag; only pure-JSON requests get the envelope.
        $exceptions->render(static function (NotFoundHttpException $e, Request $request) {
            return ErrorEnvelope::render($request, 404, 'NOT_FOUND', 'The requested resource could not be found.');
        });

        // [booking-routes] Booking-domain errors (contracts/api.md envelope).
        // Must register before the generic HttpException handler below so a
        // tampered signed URL maps to SIGNATURE_INVALID, not ROLE_FORBIDDEN.
        $exceptions->render(static function (SlotTakenException $e, Request $request) {
            if (! $request->expectsJson()) {
                return redirect()->back()->withErrors(['starts_at' => $e->getMessage()])->withInput();
            }

            return response()->json([
                'error' => $e->getMessage(),
                'code' => 'SLOT_TAKEN',
                'errors' => ['starts_at' => $e->getMessage()],
            ], 422);
        });

        $exceptions->render(static function (TransitionInvalidException $e, Request $request) {
            if (! $request->expectsJson()) {
                return redirect()->back()->withErrors(['status' => $e->getMessage()]);
            }

            return response()->json([
                'error' => $e->getMessage(),
                'code' => 'TRANSITION_INVALID',
                'errors' => ['status' => $e->getMessage()],
            ], 422);
        });

        $exceptions->render(static function (InvalidSignatureException $e, Request $request) {
            return ErrorEnvelope::render($request, 403, 'SIGNATURE_INVALID', 'This link is invalid or has expired.');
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
