<?php

namespace Database\Seeders;

use App\Services\Onboarding\OnboardingService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database by delegating to the real demo path:
     * the onboarding provisioning step (plan.md M1) creates a demo workspace
     * with an owner, a 14-day trial and the demo dataset in one transaction.
     * Users are tenant-scoped (contracts/data.md), so there is no tenant-less
     * User seeding here.
     */
    public function run(): void
    {
        app(OnboardingService::class)->provision(
            tenantName: 'Slotwise Demo',
            requestedSlug: 'demo',
            ownerName: 'Demo Owner',
            ownerEmail: 'owner@demo.test',
            password: 'demo-password',
        );
    }
}
