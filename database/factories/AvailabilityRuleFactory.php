<?php

namespace Database\Factories;

use App\Models\AvailabilityRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AvailabilityRule>
 */
class AvailabilityRuleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'weekday' => 1,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
        ];
    }
}
