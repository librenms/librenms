<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\Location;
use App\Models\User;
use App\Models\UserPref;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Permission;

final class DeviceDependencyMapTest extends TestCase
{
    use DatabaseTransactions;

    public function testFilterLimitsDevicesAndDependencies(): void
    {
        $site = Location::factory()->create();
        $other = Location::factory()->create();
        $router = Device::factory()->create(['location_id' => $site->id]);
        $switch = Device::factory()->create(['location_id' => $site->id]);
        $remote = Device::factory()->create(['location_id' => $other->id]);
        $switch->parents()->attach([$router->device_id, $remote->device_id]);

        $data = $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->postJson(route('maps.getdevices'), [
                'link_type' => 'depends',
                'filter' => ['location_id' => ['eq' => $site->id]],
            ])
            ->assertOk()
            ->json();

        $this->assertEqualsCanonicalizing([$router->device_id, $switch->device_id], array_keys($data));
        $this->assertSame([$router->device_id], array_values($data[$switch->device_id]['parents']));
    }

    public function testHighlightedDeviceOutsideFilterIsIgnored(): void
    {
        $site = Location::factory()->create();
        Device::factory()->create(['location_id' => $site->id]);
        $hidden = Device::factory()->create();
        $admin = User::factory()->admin()->create(['enabled' => 1]);

        foreach ([1, -1] as $showpath) {
            $this->actingAs($admin)
                ->postJson(route('maps.getdevices'), [
                    'link_type' => 'depends',
                    'filter' => ['location_id' => ['eq' => $site->id]],
                    'highlight_node' => $hidden->device_id,
                    'showpath' => $showpath,
                ])
                ->assertOk();
        }
    }

    public function testSavedFilterIsApplied(): void
    {
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        UserPref::setPref($admin, 'filters.device-dependency', ['location_id' => ['eq' => '1']]);

        $this->actingAs($admin)->get(route('maps.devicedependency'))
            ->assertOk()
            ->assertViewHas('filter', ['location_id' => ['eq' => '1']]);
    }

    public function testSavedFilterForHiddenFieldIsDropped(): void
    {
        Permission::findOrCreate('device.viewAll');
        $user = User::factory()->create(['enabled' => 1]);
        $user->givePermissionTo('device.viewAll');
        UserPref::setPref($user, 'filters.device-dependency', ['location_id' => ['eq' => '1'], 'search' => ['eq' => 'sw']]);

        $this->actingAs($user)->get(route('maps.devicedependency'))
            ->assertOk()
            ->assertViewHas('filter', ['search' => ['eq' => 'sw']]);
    }

    public function testLegacyGroupLinkRedirectsToFilter(): void
    {
        $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->get(route('maps.devicedependency', ['group' => 5]))
            ->assertRedirect(route('maps.devicedependency', ['filter' => ['groups.id' => ['eq' => 5]]]));
    }
}
