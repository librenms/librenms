<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\DeviceGroup> */
class DeviceGroupFactory extends Factory
{
    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->domainWord() . '-' . $this->faker->unique()->numberBetween(1, 999999),
            'desc' => $this->faker->text(255),
            'type' => 'static',
        ];
    }
}
