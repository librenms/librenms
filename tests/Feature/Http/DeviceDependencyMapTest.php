<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\TestCase;

final class DeviceDependencyMapTest extends TestCase
{
    use DatabaseTransactions;

    public function testLocationLimitsDevicesAndDependencies(): void
    {
        $site = Location::factory()->create();
        $other = Location::factory()->create();
        $router = Device::factory()->create(['location_id' => $site->id]);
        $switch = Device::factory()->create(['location_id' => $site->id]);
        $remote = Device::factory()->create(['location_id' => $other->id]);
        $switch->parents()->attach([$router->device_id, $remote->device_id]);

        $data = $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->postJson(route('maps.getdevices'), ['link_type' => 'depends', 'location' => $site->id])
            ->assertOk()
            ->json();

        $this->assertEqualsCanonicalizing([$router->device_id, $switch->device_id], array_keys($data));
        $this->assertSame([$router->device_id], array_values($data[$switch->device_id]['parents']));
    }

    public function testMapShowsSelectedLocation(): void
    {
        $site = Location::factory()->create(['location' => 'Dependency map test site']);

        $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->get(route('maps.devicedependency', ['location' => $site->id]))
            ->assertOk()
            ->assertSee('id="location-filter"', false)
            ->assertSee('Dependency map test site');
    }
}
