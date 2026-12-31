<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenancy enforcement for every tenant-owned model (contracts/tenancy.md).
 *
 * Two mandatory behaviors:
 *  1. Global scope (read path): every select/update/delete is filtered to the
 *     current tenant from TenantContext. Empty context throws — no
 *     silently-unscoped query exists.
 *  2. Create-time assertion (write path): `creating` throws if `tenant_id`
 *     is missing. No auto-fill; callers set `tenant_id` explicitly and the
 *     assertion is the backstop.
 *
 * Cross-tenant rows are filtered out, so `findOrFail()` yields 404, never
 * 403 (the 404-not-403 policy).
 */
trait BelongsToTenant
{
    /**
     * Opt-in hook for models that must be resolvable before a tenant is
     * known. Only User overrides this (global login identity per
     * contracts/data.md); once a context exists, the scope applies to User
     * queries as well.
     */
    protected static function resolvableWithoutTenant(): bool
    {
        return false;
    }

    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('belongsToTenant', static function (Builder $query): void {
            /** @var Model&self $model */
            $model = $query->getModel();
            $tenantId = TenantContext::id();

            if ($tenantId !== null) {
                $query->where($model->getTable().'.tenant_id', $tenantId);

                return;
            }

            if (! $model::resolvableWithoutTenant()) {
                throw new TenantRequiredException(
                    sprintf('Model %s was queried without tenant context.', $model::class)
                );
            }
        });

        static::creating(static function (Model $model): void {
            if ($model->getAttribute('tenant_id') === null) {
                throw new TenantRequiredException(
                    sprintf('Cannot create %s without a tenant_id.', $model::class)
                );
            }
        });
    }

    public function initializeBelongsToTenant(): void
    {
        $this->mergeFillable(['tenant_id']);
    }

    /**
     * Explicit escape hatch for the bootstrap lookups that precede tenant
     * resolution (login identity, job payload re-hydration). This is the only
     * unscoped path and it is deliberate, never silent. Callers MUST pair it
     * with an explicit tenant_id filter when the tenant is actually known.
     *
     * @return Builder<static>
     */
    public static function withoutTenantScope(): Builder
    {
        return static::query()->withoutGlobalScope('belongsToTenant');
    }
}
