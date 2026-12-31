<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Demo\DemoTenantSeeder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Standalone demo seeding (plan.md M1): replaces a tenant's data with the
 * demo dataset inside one transaction. Useful after wiping data or for
 * showcasing a fresh workspace.
 */
final class SeedDemoTenant extends Command
{
    protected $signature = 'tenant:seed-demo
        {tenant? : Tenant slug or id — defaults to the first tenant}
        {--fresh : Start from a clean slate by creating a new tenant}';

    protected $description = "Replace a tenant's data with the demo dataset (3 services, 2 staff, availability, clients, future appointments)";

    public function handle(DemoTenantSeeder $seeder): int
    {
        $tenant = $this->resolveTenant();

        if ($tenant === null) {
            $this->error('No tenant found. Create one first or use a valid slug/id.');

            return self::FAILURE;
        }

        // Console commands establish context the way queue jobs do: the
        // payload (tenant id) is re-resolved before work, never guessed.
        TenantContext::set($tenant->id);

        try {
            DB::transaction(static function () use ($seeder, $tenant): void {
                $seeder->seed($tenant);
            });
        } catch (QueryException $exception) {
            $this->error("Seeding failed: {$exception->getMessage()}");

            return self::FAILURE;
        } finally {
            TenantContext::forget();
        }

        $this->info("Demo data seeded for tenant \"{$tenant->name}\" ({$tenant->slug}).");

        return self::SUCCESS;
    }

    private function resolveTenant(): ?Tenant
    {
        $identifier = $this->argument('tenant');

        if (is_string($identifier) && ctype_digit($identifier)) {
            /** @var Tenant|null */
            return Tenant::query()->find((int) $identifier);
        }

        if (is_string($identifier) && $identifier !== '') {
            /** @var Tenant|null */
            return Tenant::query()->where('slug', $identifier)->first();
        }

        /** @var Tenant|null */
        return Tenant::query()->orderBy('id')->first();
    }
}
