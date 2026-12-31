<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Device;
use App\Models\Loadbalancer;
use Illuminate\Database\Eloquent\Factories\Factory;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;

/**
 * @extends Factory<Loadbalancer>
 */
class LoadbalancerFactory extends Factory
{
    protected $model = Loadbalancer::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'type' => LoadBalancerType::VirtualServer,
            'lb_index' => (string) $this->faker->unique()->numerify('1.####.####'),
            'name' => $this->faker->domainWord(),
            'status' => LoadBalancerStatus::Ok,
            'status_message' => null,
            'address' => $this->faker->ipv4(),
            'port' => $this->faker->randomElement([80, 443, 8080]),
            'pool' => null,
            'extra' => null,
            'disabled' => false,
            'ignore' => false,
        ];
    }
}
