<?php

namespace Database\Factories;

use App\Models\Port;
use App\Models\PortPoe;
use Illuminate\Database\Eloquent\Factories\Factory;
use LibreNMS\Enum\PoeStatus;

/**
 * @extends Factory<PortPoe>
 */
class PortPoeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'port_id' => Port::factory(),
            'consumption_mw' => $this->faker->numberBetween(1000, 14000),
            'available_mw' => 30000,
            'allocated_mw' => 15400,
            'peak_mw' => 15000,
            'status' => PoeStatus::On,
        ];
    }
}
