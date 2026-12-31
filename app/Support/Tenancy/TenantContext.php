<?php

namespace App\Support\Tenancy;

/**
 * Per-request tenant identity. Exactly one tenant is resolved per request
 * (slug on public routes, session user on app routes, job payload in queue
 * workers, Stripe customer in webhooks — contracts/tenancy.md) and stored
 * here. The context is cleared in middleware `terminate`, so state never
 * leaks between requests (critical on serverless, ADR-004).
 */
final class TenantContext
{
    private static ?int $tenantId = null;

    public static function set(int $tenantId): void
    {
        self::$tenantId = $tenantId;
    }

    public static function id(): ?int
    {
        return self::$tenantId;
    }

    /**
     * The current tenant id, or a loud failure. There is no silently-unscoped
     * query path in the app: any tenant-scoped read/write without context
     * throws (contracts/tenancy.md).
     */
    public static function requiredId(): int
    {
        return self::$tenantId
            ?? throw new TenantRequiredException('A tenant-scoped query ran without tenant context.');
    }

    public static function forget(): void
    {
        self::$tenantId = null;
    }
}
