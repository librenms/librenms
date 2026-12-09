<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\PortsFdb;
use App\Models\Port;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class FdbEntryApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/fdb-entries';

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
     * @param  array<string, mixed>  $portAttributes
     */
    private function entryOnDevice(Device $device, array $attributes = [], array $portAttributes = []): PortsFdb
    {
        $port = Port::factory()->for($device)->create($portAttributes);

        return PortsFdb::factory()->create([
            'device_id' => $device->device_id,
            'port_id' => $port->port_id,
            'mac_address' => bin2hex(random_bytes(6)),
            ...$attributes,
        ]);
    }

    /**
     * @return list<string>
     */
    private function listIds(string $query): array
    {
        return array_column($this->getJson(self::URI . '?' . $query)->assertOk()->json('data'), 'id');
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $entry = $this->entryOnDevice(Device::factory()->create(), ['mac_address' => '000a1fa3cc14', 'vlan' => 120]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->getJson(self::URI . '/' . $entry->ports_fdb_id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $entry->ports_fdb_id)
            ->assertJsonPath('data.type', 'fdb-entries')
            ->assertJsonPath('data.attributes.macAddress', '000a1fa3cc14')
            ->assertJsonPath('data.attributes.vlan', 120)
            ->assertJsonPath('data.links.self', route('api.v1.fdb-entries.show', $entry->ports_fdb_id))
            ->assertJsonMissingPath('data.attributes.deviceId')
            ->assertJsonMissingPath('data.attributes.portId')
            ->assertJsonMissingPath('data.attributes.mac_address')
            ->assertJsonPath('data.relationships.device.links.related', route('api.v1.fdb-entries.device', $entry->ports_fdb_id))
            ->assertJsonPath('data.relationships.port.links.related', route('api.v1.fdb-entries.port', $entry->ports_fdb_id))
            ->assertJsonMissingPath('data.relationships.device.data')
            ->assertJsonMissingPath('included');

        $this->assertTrue($entry->refresh()->updated_at->equalTo($response->json('data.attributes.updatedAt')));
        $this->assertTrue($entry->created_at->equalTo($response->json('data.attributes.createdAt')));
    }

    public function testFilterAndSortByVlan(): void
    {
        $device = Device::factory()->create();
        $high = $this->entryOnDevice($device, ['vlan' => 200, 'mac_address' => '00000000000a']);
        $low = $this->entryOnDevice($device, ['vlan' => 100, 'mac_address' => '00000000000b']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([(string) $low->ports_fdb_id], $this->listIds('filter[vlan]=100'));
        $this->assertSame([(string) $low->ports_fdb_id, (string) $high->ports_fdb_id], $this->listIds('sort=vlan'));
        $this->assertSame([(string) $high->ports_fdb_id, (string) $low->ports_fdb_id], $this->listIds('sort=-vlan'));
        $this->assertSame([(string) $high->ports_fdb_id, (string) $low->ports_fdb_id], $this->listIds('sort=macAddress'));
    }

    public function testSortByTimestamps(): void
    {
        $device = Device::factory()->create();
        $old = $this->entryOnDevice($device, ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00']);
        $new = $this->entryOnDevice($device, ['created_at' => '2026-02-01 00:00:00', 'updated_at' => '2026-02-01 00:00:00']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([(string) $new->ports_fdb_id, (string) $old->ports_fdb_id], $this->listIds('sort=-createdAt'));
        $this->assertSame([(string) $new->ports_fdb_id, (string) $old->ports_fdb_id], $this->listIds('sort=updatedAt'));
        $this->getJson(self::URI . '?sort=bogus')->assertStatus(400);
    }

    public function testIncludeDeviceAndPort(): void
    {
        $device = Device::factory()->create();
        $entry = $this->entryOnDevice($device);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $entry->getKey() . '?include=device,port')
            ->assertOk()
            ->assertJsonPath('data.relationships.device.data', ['id' => (string) $device->device_id, 'type' => 'devices'])
            ->assertJsonPath('data.relationships.port.data', ['id' => (string) $entry->port_id, 'type' => 'ports'])
            ->assertJsonCount(2, 'included')
            ->assertJsonFragment(['type' => 'devices', 'id' => (string) $device->device_id])
            ->assertJsonFragment(['type' => 'ports', 'id' => (string) $entry->port_id]);
        $this->getJson(self::URI . '?include=bogus')->assertStatus(400);
    }

    public function testFilterByIdDeviceAndPort(): void
    {
        $device = Device::factory()->create();
        $wanted = $this->entryOnDevice($device);
        $sameDevice = $this->entryOnDevice($device);
        $this->entryOnDevice(Device::factory()->create());
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([(string) $wanted->getKey()], $this->listIds('filter[id]=' . $wanted->getKey()));
        $this->assertSame([(string) $wanted->getKey(), (string) $sameDevice->getKey()], $this->listIds("filter[device]=$device->device_id"));
        $this->assertSame([(string) $wanted->getKey()], $this->listIds("filter[port]=$wanted->port_id"));
    }

    public function testFilterByMacAddressAcceptsCommonNotations(): void
    {
        $device = Device::factory()->create();
        $wanted = $this->entryOnDevice($device, ['mac_address' => '000a1fa3cc14']);
        $this->entryOnDevice($device, ['mac_address' => '000a1fa3cc15']);
        $this->entryOnDevice($device, ['mac_address' => 'ffa3cc140000']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $id = [(string) $wanted->getKey()];
        $this->assertSame($id, $this->listIds('filter[macAddress]=000a1fa3cc14'));
        $this->assertSame($id, $this->listIds('filter[macAddress]=00:0A:1F:A3:CC:14'));
        $this->assertSame($id, $this->listIds('filter[macAddress]=000a.1fa3.cc14'));
        $this->assertSame($id, $this->listIds('filter[macAddress][in]=00-0a-1f-a3-cc-14,00:00:00:00:00:01'));
        $this->assertCount(2, $this->listIds('filter[macAddress][starts_with]=00:0a:1f'));
        $this->assertSame($id, $this->listIds('filter[search][contains]=a3:cc:14&filter[device]=' . $device->device_id . '&filter[macAddress][starts_with]=00'));
        // single digit octets are padded, set operators are normalized as well
        $this->assertSame($id, $this->listIds('filter[macAddress]=0:a:1f:a3:cc:14'));
        $this->assertSame($id, $this->listIds('filter[search][in][]=00:0a:1f:a3:cc:14'));
        $this->assertNotContains($id[0], $this->listIds('filter[search][not_in][]=00:0A:1F:A3:CC:14'));
        $this->getJson(self::URI . '?filter[macAddress]=not-a-mac')->assertStatus(400);
        $this->getJson(self::URI . '?filter[bogus]=1')->assertStatus(400);
    }

    public function testApiAccessPermissionIsRequired(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('global-read'));
        Sanctum::actingAs($user);

        $this->getJson(self::URI)->assertForbidden();
    }

    public function testViewAnyPermissionIsRequired(): void
    {
        $entry = $this->entryOnDevice(Device::factory()->create());
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $entry->getKey())->assertForbidden();
    }

    public function testViewAllListsEveryEntry(): void
    {
        $this->entryOnDevice(Device::factory()->create());
        $this->entryOnDevice(Device::factory()->create());
        Sanctum::actingAs($this->userWithPermissions(['port.viewAll']));

        $this->getJson(self::URI)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.page.total', 2);
    }

    public function testViewPermissionOnlyListsEntriesOnAccessiblePorts(): void
    {
        $visible = $this->entryOnDevice(Device::factory()->create());
        $hidden = $this->entryOnDevice(Device::factory()->create());

        $user = $this->userWithPermissions(['port.view']);
        $user->portsOwned()->attach($visible->port_id);
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible->getKey()], $this->listIds(''));
        $this->getJson(self::URI . '/' . $visible->getKey())->assertOk();
        $this->getJson(self::URI . '/' . $hidden->getKey())->assertForbidden();
    }

    public function testViewPermissionWithDeviceAccessSeesDeviceEntries(): void
    {
        $accessible = Device::factory()->create();
        $visible = $this->entryOnDevice($accessible);
        $hidden = $this->entryOnDevice(Device::factory()->create());

        $user = $this->userWithPermissions(['port.view']);
        $user->devicesOwned()->attach($accessible->device_id);
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible->getKey()], $this->listIds(''));
        $this->getJson(self::URI . '/' . $visible->getKey())->assertOk();
        $this->getJson(self::URI . '/' . $visible->getKey() . '/port')->assertOk();
        // the device is its own resource's call: port.view alone grants no device permission
        $this->getJson(self::URI . '/' . $visible->getKey() . '/device')->assertForbidden();
        $this->getJson(self::URI . '/' . $hidden->getKey())->assertForbidden();
        $this->getJson(self::URI . '/' . $hidden->getKey() . '/device')->assertForbidden();
        $this->getJson(self::URI . '/' . $hidden->getKey() . '/port')->assertForbidden();
    }

    public function testDeviceAndPortRelationshipEndpoints(): void
    {
        $device = Device::factory()->create();
        $entry = $this->entryOnDevice($device, [], ['ifName' => 'Gi0/1']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $entry->getKey() . '/device')
            ->assertOk()
            ->assertJsonPath('data.type', 'devices')
            ->assertJsonPath('data.id', (string) $device->device_id);

        $this->getJson(self::URI . '/' . $entry->getKey() . '/port')
            ->assertOk()
            ->assertJsonPath('data.type', 'ports')
            ->assertJsonPath('data.id', (string) $entry->port_id)
            ->assertJsonPath('data.attributes.name', 'Gi0/1');
    }

    public function testPortRelationshipOfAnEntryWithoutAPortIsEmpty(): void
    {
        $device = Device::factory()->create();
        $entry = PortsFdb::factory()->create(['device_id' => $device->device_id, 'port_id' => 0]);
        Sanctum::actingAs(User::factory()->admin()->create());

        // JSON:API: an empty to-one related link is 200 with null data, not 404
        $uri = self::URI . '/' . $entry->getKey() . '/port';
        $this->getJson($uri)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertExactJson([
                'links' => ['self' => url($uri)],
                'data' => null,
                'jsonapi' => ['version' => '1.1'],
            ]);
        $this->getJson(self::URI . '/' . $entry->getKey() . '?include=device,port')
            ->assertOk()
            ->assertJsonPath('data.relationships.port.data', null)
            ->assertJsonCount(1, 'included');
        $this->getJson(self::URI . '/999999999/port')->assertNotFound();
    }

    public function testWritesAreNotAllowed(): void
    {
        $entry = $this->entryOnDevice(Device::factory()->create());
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, [])->assertStatus(405);
        $this->putJson(self::URI . '/' . $entry->getKey(), [])->assertStatus(405);
        $this->patchJson(self::URI . '/' . $entry->getKey(), [])->assertStatus(405);
        $this->deleteJson(self::URI . '/' . $entry->getKey())->assertStatus(405);

        $this->assertModelExists($entry);
    }

    public function testListQueriesDoNotGrowWithEntries(): void
    {
        $ids = collect(range(1, 5))
            ->map(fn () => $this->entryOnDevice(Device::factory()->create())->getKey())
            ->implode(',');
        Sanctum::actingAs(User::factory()->admin()->create());

        $queries = function (int $pageSize) use ($ids): int {
            DeviceCache::flush();
            DB::flushQueryLog();
            $this->getJson(self::URI . "?filter[id][in]=$ids&include=device,port&page[size]=$pageSize")->assertOk();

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
        $entry = $this->entryOnDevice(Device::factory()->create());
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $entry->getKey())->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame(['macAddress', 'vlan', 'createdAt', 'updatedAt'], array_keys($data['attributes']));
        $this->assertSame(['device', 'port'], array_keys($data['relationships']));
    }
}
