<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class DeviceGroupApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/device-groups';

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('api-test'));
        foreach (['api.access', ...$permissions] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function groupWithDevices(array $attributes = [], Device ...$devices): DeviceGroup
    {
        $group = DeviceGroup::factory()->create($attributes);
        $group->devices()->attach(array_map(fn (Device $device): int => $device->device_id, $devices ?: [Device::factory()->create()]));

        return $group;
    }

    /**
     * @return list<string>
     */
    private function listIds(string $query, string $uri = self::URI): array
    {
        return array_column($this->getJson($uri . '?' . $query)->assertOk()->json('data'), 'id');
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $group = $this->groupWithDevices(['name' => 'core-switches', 'desc' => 'Core switches', 'type' => 'static']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $group->id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $group->id)
            ->assertJsonPath('data.type', 'device-groups')
            ->assertJsonPath('data.attributes.name', 'core-switches')
            ->assertJsonPath('data.attributes.description', 'Core switches')
            ->assertJsonPath('data.attributes.groupType', 'static')
            ->assertJsonMissingPath('data.attributes.rules')
            ->assertJsonMissingPath('data.attributes.desc')
            ->assertJsonPath('data.links.self', route('api.v1.device-groups.show', $group->id))
            ->assertJsonPath('data.relationships.devices.links.related', route('api.v1.device-groups.devices', $group->id))
            ->assertJsonMissingPath('data.relationships.devices.data');
    }

    public function testFilterAndSort(): void
    {
        $b = $this->groupWithDevices(['name' => 'b-routers', 'desc' => 'Edge routers', 'type' => 'static']);
        $a = $this->groupWithDevices(['name' => 'a-switches', 'desc' => 'Access switches', 'type' => 'dynamic']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->id,$b->id";
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[name]=a-switches"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[groupType]=static"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[search]=edge"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=groupType"));
        $this->assertSame([(string) $b->id, (string) $a->id], $this->listIds("$ids&sort=-groupType"));
        $this->getJson(self::URI . '?sort=description')->assertStatus(400);
        $this->getJson(self::URI . '?filter[description]=x')->assertStatus(400);
    }

    public function testViewAnyPermissionIsRequired(): void
    {
        $group = $this->groupWithDevices();
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $group->id)->assertForbidden();
    }

    public function testViewAllListsEveryGroup(): void
    {
        $a = $this->groupWithDevices();
        $b = $this->groupWithDevices();
        Sanctum::actingAs($this->userWithPermissions(['device-group.viewAll']));

        $this->assertEqualsCanonicalizing([(string) $a->id, (string) $b->id], $this->listIds("filter[id][in]=$a->id,$b->id"));
    }

    public function testViewPermissionOnlyListsGroupsWithAccessibleDevices(): void
    {
        $device = Device::factory()->create();
        $visible = $this->groupWithDevices([], $device);
        $hidden = $this->groupWithDevices();

        $user = $this->userWithPermissions(['device-group.view']);
        $user->devicesOwned()->attach($device->device_id);
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible->id], $this->listIds("filter[id][in]=$visible->id,$hidden->id"));
        $this->getJson(self::URI . '/' . $visible->id)->assertOk();
        $this->getJson(self::URI . '/' . $hidden->id)->assertForbidden();
    }

    public function testDevicesRelationshipListsTheGroupDevices(): void
    {
        $devices = Device::factory()->count(2)->create();
        $group = $this->groupWithDevices([], ...$devices);
        $this->groupWithDevices();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertEqualsCanonicalizing(
            $devices->map(fn (Device $device): string => (string) $device->device_id)->all(),
            $this->listIds('', self::URI . "/$group->id/devices"),
        );
    }

    public function testDevicesRelationshipOnlyListsAccessibleDevices(): void
    {
        $visible = Device::factory()->create();
        $group = $this->groupWithDevices([], $visible, Device::factory()->create());

        $user = $this->userWithPermissions(['device-group.view', 'device.view']);
        $user->devicesOwned()->attach($visible->device_id);
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible->device_id], $this->listIds('', self::URI . "/$group->id/devices"));
    }

    public function testDevicesRelationshipRequiresAccessToTheGroup(): void
    {
        $device = Device::factory()->create();
        $group = $this->groupWithDevices([], $device);

        $user = $this->userWithPermissions(['device.view']);
        $user->devicesOwned()->attach($device->device_id);
        Sanctum::actingAs($user);

        $this->getJson(self::URI . "/$group->id/devices")->assertForbidden();
    }

    public function testWritesAreNotAllowed(): void
    {
        $group = $this->groupWithDevices();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, [])->assertStatus(405);
        $this->putJson(self::URI . '/' . $group->id, [])->assertStatus(405);
        $this->patchJson(self::URI . '/' . $group->id, [])->assertStatus(405);
        $this->deleteJson(self::URI . '/' . $group->id)->assertStatus(405);

        $this->assertModelExists($group);
    }

    public function testListQueriesDoNotGrowWithGroups(): void
    {
        $ids = collect(range(1, 5))->map(fn (): int => $this->groupWithDevices()->id)->implode(',');
        Sanctum::actingAs(User::factory()->admin()->create());

        $queries = function (int $pageSize) use ($ids): int {
            DB::flushQueryLog();
            $this->getJson(self::URI . "?filter[id][in]=$ids&page[size]=$pageSize")->assertOk();

            return count(DB::getQueryLog());
        };

        DB::enableQueryLog();
        $queries(1); // warm up user and permission caches
        $this->assertSame($queries(1), $queries(5));
    }

    /**
     * The document shape clients rely on. Adding to it is fine, changing or removing anything
     * needs a new API version once v1 is out of beta, see doc/Developing/API-v1.md.
     */
    public function testDocumentShapeIsFrozen(): void
    {
        $group = $this->groupWithDevices();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $group->id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame(['name', 'description', 'groupType'], array_keys($data['attributes']));
        $this->assertSame(['devices'], array_keys($data['relationships']));
    }
}
