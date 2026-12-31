<?php

namespace Database\Factories;

use App\Models\AvailabilityException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<AvailabilityException>
 */
class AvailabilityExceptionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => Carbon::now()->toDateString(),
            'is_off' => true,
            'custom_window' => null,
        ];
    }
}
