<?php

namespace App\Services\Onboarding;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Services\Demo\DemoTenantSeeder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The onboarding wizard's single atomic step (plan.md M1, contracts/api.md):
 * tenant + owner + 14-day trial + demo seed, all inside one DB transaction.
 * Any failure inside rolls everything back — no half-provisioned tenants.
 */
final class OnboardingService
{
    public function __construct(
        private readonly SlugGenerator $slugs,
        private readonly DemoTenantSeeder $demoSeeder,
    ) {}

    public function provision(
        string $tenantName,
        ?string $requestedSlug,
        string $ownerName,
        string $ownerEmail,
        string $password,
    ): ProvisionedTenant {
        try {
            return DB::transaction(function () use ($tenantName, $requestedSlug, $ownerName, $ownerEmail, $password): ProvisionedTenant {
                $slug = $this->slugs->generate($tenantName, $requestedSlug);

                $tenant = Tenant::query()->create([
                    'name' => $tenantName,
                    'slug' => $slug,
                    'trial_ends_at' => Carbon::now()->addDays(config()->integer('slotwise.trial_days')),
                ]);

                // Provisioning resolves a tenant before any session exists,
                // so this is the request's tenancy resolver for its duration
                // (same pattern as queue jobs re-establishing context).
                TenantContext::set($tenant->id);

                try {
                    $owner = $tenant->users()->create([
                        'name' => $ownerName,
                        'email' => $ownerEmail,
                        'password' => $password,
                        'role' => UserRole::Owner,
                    ]);

                    $this->demoSeeder->seed($tenant);

                    return new ProvisionedTenant($tenant, $owner);
                } finally {
                    TenantContext::forget();
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Two concurrent registrations raced for the same slug; the DB
            // unique constraint is the authority (see SlugGenerator).
            throw ValidationException::withMessages([
                'slug' => 'That workspace address is already taken — pick another.',
            ]);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'slug' => $exception->getMessage(),
            ]);
        }
    }
}
