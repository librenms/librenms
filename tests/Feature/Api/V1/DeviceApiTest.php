<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\Port;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;

final class DeviceApiTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
    }

    private function actingAsAdmin(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    /**
     * A user with the user role who can only see the given devices.
     */
    private function actingAsUserOf(Device ...$devices): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo(Permission::findOrCreate('api.access'));
        $user->devicesOwned()->attach(array_map(fn (Device $device) => $device->device_id, $devices));

        Sanctum::actingAs($user);
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $device = Device::factory()->create(['sysName' => 'core1', 'disabled' => 1, 'status' => 1]);
        $this->actingAsAdmin();

        $this->getJson("/api/v1/devices/$device->device_id")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertJsonPath('data.id', (string) $device->device_id)
            ->assertJsonPath('data.type', 'devices')
            ->assertJsonPath('data.attributes.hostname', $device->hostname)
            ->assertJsonPath('data.attributes.systemName', 'core1')
            ->assertJsonPath('data.attributes.isUp', true)
            ->assertJsonPath('data.attributes.isMonitored', false)
            ->assertJsonMissingPath('data.attributes.sysName')
            ->assertJsonPath('data.links.self', route('api.v1.devices.show', $device->device_id))
            ->assertJsonPath('data.relationships.ports.links.related', route('api.v1.devices.ports', $device->device_id))
            ->assertJsonMissingPath('data.relationships.ports.data');
    }

    public function testIndexIsPaginated(): void
    {
        Device::factory()->count(3)->create();
        $this->actingAsAdmin();
        $total = Device::count();

        $this->getJson('/api/v1/devices?page[size]=2&page[number]=2')
            ->assertOk()
            ->assertJsonCount(min(2, $total - 2), 'data')
            ->assertJsonPath('meta.page.currentPage', 2)
            ->assertJsonPath('meta.page.perPage', 2)
            ->assertJsonPath('meta.page.total', $total)
            ->assertJsonPath('links.prev', url('/api/v1/devices?' . http_build_query(['page' => ['number' => 1, 'size' => 2]])));
    }

    public function testIndexOnlyListsAccessibleDevices(): void
    {
        $visible = Device::factory()->create();
        Device::factory()->create();
        $this->actingAsUserOf($visible);

        $this->getJson('/api/v1/devices')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $visible->device_id);
    }

    public function testShowRequiresAccessToTheDevice(): void
    {
        $visible = Device::factory()->create();
        $hidden = Device::factory()->create();
        $this->actingAsUserOf($visible);

        $this->getJson("/api/v1/devices/$visible->device_id")->assertOk();
        $this->getJson("/api/v1/devices/$hidden->device_id")->assertForbidden();
    }

    public function testFilterAndSort(): void
    {
        $b = Device::factory()->create(['os' => 'apifilteros', 'hostname' => 'b.example.com', 'disabled' => 0]);
        $a = Device::factory()->create(['os' => 'apifilteros', 'hostname' => 'a.example.com', 'disabled' => 0]);
        Device::factory()->create(['os' => 'apifilteros', 'hostname' => 'c.example.com', 'disabled' => 1]);
        Device::factory()->create(['os' => 'otheros']);
        $this->actingAsAdmin();

        $ids = fn (string $query): array => array_column($this->getJson("/api/v1/devices?$query")->assertOk()->json('data'), 'id');

        $this->assertSame([(string) $a->device_id, (string) $b->device_id], $ids('filter[os]=apifilteros&filter[isMonitored]=true&sort=hostname'));
        $this->assertSame([(string) $b->device_id, (string) $a->device_id], $ids('filter[os][eq]=apifilteros&filter[isMonitored]=true&sort=-hostname'));
        $this->assertCount(1, $ids('filter[os]=apifilteros&filter[hostname][starts_with]=c.'));
        $this->assertCount(3, $ids('filter[os]=apifilteros&filter[isMonitored][in]=true,false'));
        $this->assertCount(1, $ids('filter[os]=apifilteros&filter[isMonitored][neq]=true'));

        // an ordering of true and false has no meaning
        $this->getJson('/api/v1/devices?filter[isMonitored][gt]=false')->assertStatus(400);
    }

    public function testSparseFieldsets(): void
    {
        $device = Device::factory()->create();
        $this->actingAsAdmin();

        $attributes = $this->getJson("/api/v1/devices/$device->device_id?fields[devices]=hostname,os")->assertOk()->json('data.attributes');

        $this->assertSame(['hostname', 'os'], array_keys($attributes));

        // fieldsets select relationships too
        $this->getJson("/api/v1/devices/$device->device_id?fields[devices]=hostname")
            ->assertOk()
            ->assertJsonMissingPath('data.relationships');
        $this->getJson("/api/v1/devices/$device->device_id?fields[devices]=hostname,ports")
            ->assertOk()
            ->assertJsonPath('data.relationships.ports.links.related', route('api.v1.devices.ports', $device->device_id));

        // an empty fieldset selects no fields
        $this->getJson("/api/v1/devices/$device->device_id?fields[devices]=")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $device->device_id)
            ->assertJsonMissingPath('data.attributes')
            ->assertJsonMissingPath('data.relationships');
    }

    public function testPortsRelationshipListsTheDevicePorts(): void
    {
        $device = Device::factory()->create();
        $ports = Port::factory()->count(2)->for($device)->create();
        Port::factory()->for(Device::factory())->create();
        $this->actingAsUserOf($device);

        $response = $this->getJson("/api/v1/devices/$device->device_id/ports")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'ports')
            ->assertJsonPath('meta.page.total', 2);

        $this->assertEqualsCanonicalizing($ports->pluck('port_id')->map(fn ($id): string => (string) $id)->all(), array_column($response->json('data'), 'id'));
    }

    public function testPortsRelationshipRequiresAccessToTheDevice(): void
    {
        $visible = Device::factory()->create();
        $hidden = Device::factory()->create();
        $this->actingAsUserOf($visible);

        $this->getJson("/api/v1/devices/$hidden->device_id/ports")->assertForbidden();
    }

    public function testGroupsRelationshipListsTheDeviceGroups(): void
    {
        $device = Device::factory()->create();
        $groups = DeviceGroup::factory()->count(2)->create();
        $device->groups()->attach($groups->modelKeys());
        DeviceGroup::factory()->create()->devices()->attach(Device::factory()->create());
        $this->actingAsAdmin();

        $response = $this->getJson("/api/v1/devices/$device->device_id/groups")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'device-groups');

        $this->assertEqualsCanonicalizing(array_map(strval(...), $groups->modelKeys()), array_column($response->json('data'), 'id'));
    }

    public function testGroupsRelationshipNeedsDeviceGroupPermission(): void
    {
        $device = Device::factory()->create();
        DeviceGroup::factory()->create()->devices()->attach($device);
        $user = User::factory()->create();
        foreach (['api.access', 'device.view'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $user->devicesOwned()->attach($device->device_id);
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/devices/$device->device_id")->assertOk();
        $this->getJson("/api/v1/devices/$device->device_id/groups")->assertForbidden();
    }

    public function testLocationRelationship(): void
    {
        $location = Location::factory()->create(['location' => 'Data Centre 1']);
        $device = Device::factory()->create(['location_id' => $location->id]);
        $this->actingAsAdmin();

        $this->getJson("/api/v1/devices/$device->device_id")
            ->assertOk()
            ->assertJsonPath('data.relationships.location.links.related', route('api.v1.devices.location', $device->device_id))
            ->assertJsonMissingPath('data.relationships.location.data')
            ->assertJsonMissingPath('included');

        $this->getJson("/api/v1/devices/$device->device_id?include=location")
            ->assertOk()
            ->assertJsonPath('data.relationships.location.data', ['id' => (string) $location->id, 'type' => 'locations'])
            ->assertJsonPath('included.0.type', 'locations')
            ->assertJsonPath('included.0.attributes.name', 'Data Centre 1');

        $this->getJson("/api/v1/devices/$device->device_id/location")
            ->assertOk()
            ->assertJsonPath('data.type', 'locations')
            ->assertJsonPath('data.id', (string) $location->id);
    }

    public function testLocationRelationshipOfADeviceWithoutALocationIsEmpty(): void
    {
        $device = Device::factory()->create(['location_id' => null]);
        $this->actingAsAdmin();

        $this->getJson("/api/v1/devices/$device->device_id/location")->assertOk()->assertJsonPath('data', null);
        $this->getJson("/api/v1/devices/$device->device_id?include=location")
            ->assertOk()
            ->assertJsonPath('data.relationships.location.data', null)
            ->assertJsonMissingPath('included');
    }

    public function testFilterByLocation(): void
    {
        $location = Location::factory()->create();
        $device = Device::factory()->create(['location_id' => $location->id]);
        Device::factory()->create(['location_id' => Location::factory()->create()->id]);
        $this->actingAsAdmin();

        $this->getJson("/api/v1/devices?filter[location]=$location->id")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $device->device_id);
    }

    public function testLocationNeedsItsOwnPermission(): void
    {
        $device = Device::factory()->create(['location_id' => Location::factory()->create()->id]);
        $user = User::factory()->create();
        foreach (['api.access', 'device.view'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $user->devicesOwned()->attach($device->device_id);
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/devices/$device->device_id?include=location")->assertOk()->assertJsonMissingPath('included');
        $this->getJson("/api/v1/devices/$device->device_id/location")->assertForbidden();
    }

    /**
     * The document shape clients rely on. Adding to it is fine, changing or removing anything
     * needs a new API version once v1 is out of beta, see doc/Developing/API-v1.md.
     */
    public function testDocumentShapeIsFrozen(): void
    {
        $device = Device::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson("/api/v1/devices/$device->device_id")->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame([
            'displayName',
            'hostname',
            'ipAddress',
            'description',
            'notes',
            'systemName',
            'systemDescription',
            'systemContact',
            'sysObjectID',
            'isUp',
            'statusReason',
            'uptime',
            'deviceType',
            'os',
            'osVersion',
            'osFeatures',
            'hardware',
            'serialNumber',
            'bgpLocalAs',
            'isMonitored',
            'isIgnored',
            'isStatusIgnored',
            'isAlertingEnabled',
            'lastPolledAt',
            'lastPollDuration',
            'lastDiscoveredAt',
            'lastDiscoveryDuration',
            'createdAt',
        ], array_keys($data['attributes']));
        $this->assertSame(['location', 'ports', 'groups'], array_keys($data['relationships']));
    }
}
