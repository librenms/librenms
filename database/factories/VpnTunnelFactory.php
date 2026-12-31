<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\VpnTunnel;
use Illuminate\Database\Eloquent\Factories\Factory;
use LibreNMS\Enum\VpnTunnelStatus;

/** @extends Factory<VpnTunnel> */
class VpnTunnelFactory extends Factory
{
    public function definition(): array
    {
        $peer = $this->faker->unique()->ipv4();

        return [
            'device_id' => $this->faker->numberBetween(1, 100),
            'tunnel_index' => $peer,
            'tunnel_name' => 'tunnel-' . $this->faker->word(),
            'tunnel_status' => $this->faker->randomElement(VpnTunnelStatus::cases()),
            'local_addr' => $this->faker->ipv4(),
            'local_port' => 500,
            'peer_addr' => $peer,
            'peer_port' => 500,
        ];
    }
}
