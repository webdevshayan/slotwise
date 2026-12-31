<?php

namespace Database\Factories;

use App\Enums\TenantPlan;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterMaking(function (Tenant $tenant): void {
            $tenant->slug ??= $this->uniqueSlug($tenant->name);
        });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'plan' => TenantPlan::None,
            'stripe_id' => null,
            'trial_ends_at' => Carbon::now()->addDays(14),
            'timezone' => 'UTC',
            'currency' => 'usd',
        ];
    }

    private function uniqueSlug(string $name): string
    {
        do {
            $slug = str($name)->slug()->append('-'.strtolower($this->randomToken()))->toString();
        } while (Tenant::query()->where('slug', $slug)->exists());

        return $slug;
    }

    private function randomToken(): string
    {
        return substr(bin2hex(random_bytes(4)), 0, 6);
    }
}
