<?php

declare(strict_types=1);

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
            'consumption' => $this->faker->randomFloat(3, 1, 14),
            'available' => 30,
            'allocated' => 15.4,
            'peak' => 15,
            'status' => PoeStatus::On,
        ];
    }
}
