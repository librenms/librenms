<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\BgpPeer;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class BgpPeerApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/routing/bgp-peers';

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
    private function peerOnDevice(Device $device, array $attributes = []): BgpPeer
    {
        return BgpPeer::factory()->for($device)->create($attributes);
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $peer = $this->peerOnDevice(Device::factory()->create(), [
            'bgpPeerIdentifier' => '192.0.2.1',
            'bgpPeerRemoteAddr' => '192.0.2.1',
            'bgpPeerRemoteAs' => 4200000000,
            'bgpPeerState' => 'established',
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $peer->bgpPeer_id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $peer->bgpPeer_id)
            ->assertJsonPath('data.type', 'bgp-peers')
            ->assertJsonPath('data.attributes.identifier', '192.0.2.1')
            ->assertJsonPath('data.attributes.remoteAs', 4200000000)
            ->assertJsonPath('data.attributes.state', 'established')
            ->assertJsonMissingPath('data.attributes.bgpPeerState')
            ->assertJsonPath('data.links.self', url(self::URI . '/' . $peer->bgpPeer_id))
            ->assertJsonPath('data.relationships.device.links.related', url(self::URI . '/' . $peer->bgpPeer_id . '/device'))
            ->assertJsonMissingPath('data.relationships.device.data')
            ->assertJsonMissingPath('included');
    }

    public function testIncludeDevice(): void
    {
        $device = Device::factory()->create();
        $peer = $this->peerOnDevice($device);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $peer->bgpPeer_id . '?include=device')
            ->assertOk()
            ->assertJsonPath('data.relationships.device.data', ['id' => (string) $device->device_id, 'type' => 'devices'])
            ->assertJsonCount(1, 'included')
            ->assertJsonPath('included.0.links.self', route('api.v1.devices.show', $device->device_id));
    }

    public function testFilters(): void
    {
        $device = Device::factory()->create();
        $wanted = $this->peerOnDevice($device, ['bgpPeerRemoteAs' => 65001, 'bgpPeerState' => 'established', 'astext' => 'Example Transit']);
        $this->peerOnDevice($device, ['bgpPeerRemoteAs' => 65002, 'bgpPeerState' => 'idle', 'astext' => 'Other']);
        $this->peerOnDevice(Device::factory()->create(), ['bgpPeerRemoteAs' => 65001, 'bgpPeerState' => 'idle', 'astext' => 'Other']);
        Sanctum::actingAs(User::factory()->admin()->create());

        foreach ([
            "filter[device]=$device->device_id&filter[remoteAs]=65001",
            'filter[state]=established',
            'filter[search][contains]=transit',
        ] as $query) {
            $ids = array_column($this->getJson(self::URI . "?$query")->assertOk()->json('data'), 'id');
            $this->assertSame([(string) $wanted->bgpPeer_id], $ids, $query);
        }
    }

    public function testSortByRemoteAs(): void
    {
        $device = Device::factory()->create();
        $b = $this->peerOnDevice($device, ['bgpPeerRemoteAs' => 65002]);
        $a = $this->peerOnDevice($device, ['bgpPeerRemoteAs' => 65001]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = array_column($this->getJson(self::URI . '?sort=remoteAs')->assertOk()->json('data'), 'id');

        $this->assertSame([(string) $a->bgpPeer_id, (string) $b->bgpPeer_id], $ids);
    }

    public function testViewAnyPermissionIsRequired(): void
    {
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
    }

    public function testViewAllListsEveryPeer(): void
    {
        $this->peerOnDevice(Device::factory()->create());
        $this->peerOnDevice(Device::factory()->create());
        Sanctum::actingAs($this->userWithPermissions(['routing.viewAll']));

        $this->getJson(self::URI)->assertOk()->assertJsonPath('meta.page.total', 2);
    }

    public function testViewPermissionOnlySeesPeersOnAccessibleDevices(): void
    {
        $accessible = Device::factory()->create();
        $visible = $this->peerOnDevice($accessible);
        $hidden = $this->peerOnDevice(Device::factory()->create());

        $user = $this->userWithPermissions(['routing.view']);
        $user->devicesOwned()->attach($accessible->device_id);
        Sanctum::actingAs($user);

        $this->getJson(self::URI)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $visible->bgpPeer_id);
        $this->getJson(self::URI . '/' . $visible->bgpPeer_id)->assertOk();
        $this->getJson(self::URI . '/' . $hidden->bgpPeer_id)->assertForbidden();
        $this->getJson(self::URI . '/' . $hidden->bgpPeer_id . '/device')->assertForbidden();
    }

    public function testDeviceRelationshipEndpoint(): void
    {
        $device = Device::factory()->create();
        $peer = $this->peerOnDevice($device);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $peer->bgpPeer_id . '/device')
            ->assertOk()
            ->assertJsonPath('data.type', 'devices')
            ->assertJsonPath('data.id', (string) $device->device_id);
    }

    public function testWritesAreNotAllowed(): void
    {
        $peer = $this->peerOnDevice(Device::factory()->create());
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, [])->assertStatus(405);
        $this->patchJson(self::URI . '/' . $peer->bgpPeer_id, [])->assertStatus(405);
        $this->deleteJson(self::URI . '/' . $peer->bgpPeer_id)->assertStatus(405);
    }

    public function testListQueriesDoNotGrowWithPeers(): void
    {
        $ids = collect(range(1, 5))
            ->map(fn () => $this->peerOnDevice(Device::factory()->create())->bgpPeer_id)
            ->implode(',');
        Sanctum::actingAs(User::factory()->admin()->create());

        $queries = function (int $pageSize) use ($ids): int {
            DeviceCache::flush();
            DB::flushQueryLog();
            $this->getJson(self::URI . "?filter[id][in]=$ids&include=device&page[size]=$pageSize")->assertOk();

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
        $peer = $this->peerOnDevice(Device::factory()->create());
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $peer->bgpPeer_id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame([
            'identifier',
            'remoteAddress',
            'remoteAs',
            'remoteAsName',
            'localAddress',
            'description',
            'vrfName',
            'state',
            'adminStatus',
            'establishedTime',
            'lastErrorCode',
            'lastErrorSubcode',
            'lastErrorText',
            'inUpdates',
            'outUpdates',
            'inTotalMessages',
            'outTotalMessages',
            'inUpdateElapsedTime',
        ], array_keys($data['attributes']));
        $this->assertSame(['device'], array_keys($data['relationships']));
    }
}
