<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class LocationApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/locations';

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
     * A location with a device, or with the given devices.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function locationWithDevices(array $attributes = [], int $devices = 1): Location
    {
        $location = Location::factory()->create($attributes);
        Device::factory()->count($devices)->create(['location_id' => $location->id]);

        return $location;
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
        $location = $this->locationWithDevices(['location' => 'Data Centre 1', 'lat' => 51.5, 'lng' => -0.125, 'fixed_coordinates' => true]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $location->id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $location->id)
            ->assertJsonPath('data.type', 'locations')
            ->assertJsonPath('data.attributes.name', 'Data Centre 1')
            ->assertJsonPath('data.attributes.latitude', 51.5)
            ->assertJsonPath('data.attributes.longitude', -0.125)
            ->assertJsonPath('data.attributes.hasFixedCoordinates', true)
            ->assertJsonMissingPath('data.attributes.location')
            ->assertJsonMissingPath('data.attributes.lat')
            ->assertJsonPath('data.links.self', route('api.v1.locations.show', $location->id))
            ->assertJsonPath('data.relationships.devices.links.related', route('api.v1.locations.devices', $location->id))
            ->assertJsonMissingPath('data.relationships.devices.data');
    }

    public function testLocationWithoutCoordinates(): void
    {
        $location = $this->locationWithDevices(['location' => 'Unknown']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $location->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.latitude', null)
            ->assertJsonPath('data.attributes.longitude', null)
            ->assertJsonPath('data.attributes.hasFixedCoordinates', false);
    }

    public function testFilterAndSort(): void
    {
        $b = $this->locationWithDevices(['location' => 'B Wellington', 'fixed_coordinates' => true]);
        $a = $this->locationWithDevices(['location' => 'A Auckland']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->id,$b->id";
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[name]=A%20Auckland"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[hasFixedCoordinates]=true"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[search]=wellington"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $b->id, (string) $a->id], $this->listIds("$ids&sort=-name"));
        $this->assertCount(2, $this->listIds("$ids&sort=-updatedAt"));
        $this->getJson(self::URI . '?sort=latitude')->assertStatus(400);
        $this->getJson(self::URI . '?filter[latitude]=1')->assertStatus(400);
    }

    public function testViewAnyPermissionIsRequired(): void
    {
        $location = $this->locationWithDevices();
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $location->id)->assertForbidden();
    }

    public function testViewAllListsEveryLocation(): void
    {
        $a = $this->locationWithDevices();
        $b = $this->locationWithDevices();
        Sanctum::actingAs($this->userWithPermissions(['location.viewAll']));

        $this->assertEqualsCanonicalizing([(string) $a->id, (string) $b->id], $this->listIds("filter[id][in]=$a->id,$b->id"));
    }

    public function testViewPermissionOnlyListsLocationsWithAccessibleDevices(): void
    {
        $visible = $this->locationWithDevices();
        $hidden = $this->locationWithDevices();

        $user = $this->userWithPermissions(['location.view']);
        $user->devicesOwned()->attach($visible->devices()->value('device_id'));
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible->id], $this->listIds("filter[id][in]=$visible->id,$hidden->id"));
        $this->getJson(self::URI . '/' . $visible->id)->assertOk();
        $this->getJson(self::URI . '/' . $hidden->id)->assertForbidden();
    }

    public function testDevicesRelationshipListsTheLocationDevices(): void
    {
        $location = $this->locationWithDevices([], 2);
        $this->locationWithDevices();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertEqualsCanonicalizing(
            $location->devices()->pluck('device_id')->map(fn (mixed $id): string => (string) $id)->all(),
            $this->listIds('', self::URI . "/$location->id/devices"),
        );
    }

    public function testDevicesRelationshipOnlyListsAccessibleDevices(): void
    {
        $location = $this->locationWithDevices([], 2);
        $visible = $location->devices()->value('device_id');

        $user = $this->userWithPermissions(['location.view', 'device.view']);
        $user->devicesOwned()->attach($visible);
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible], $this->listIds('', self::URI . "/$location->id/devices"));
    }

    public function testDevicesRelationshipRequiresAccessToTheLocation(): void
    {
        $location = $this->locationWithDevices();

        $user = $this->userWithPermissions(['device.view']);
        $user->devicesOwned()->attach($location->devices()->value('device_id'));
        Sanctum::actingAs($user);

        $this->getJson(self::URI . "/$location->id/devices")->assertForbidden();
    }

    public function testWritesAreNotAllowed(): void
    {
        $location = $this->locationWithDevices();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, [])->assertStatus(405);
        $this->putJson(self::URI . '/' . $location->id, [])->assertStatus(405);
        $this->patchJson(self::URI . '/' . $location->id, [])->assertStatus(405);
        $this->deleteJson(self::URI . '/' . $location->id)->assertStatus(405);

        $this->assertModelExists($location);
    }

    public function testListQueriesDoNotGrowWithLocations(): void
    {
        $ids = collect(range(1, 5))->map(fn (): int => $this->locationWithDevices()->id)->implode(',');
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
        $location = $this->locationWithDevices();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $location->id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame(['name', 'latitude', 'longitude', 'hasFixedCoordinates', 'updatedAt'], array_keys($data['attributes']));
        $this->assertSame(['devices'], array_keys($data['relationships']));
    }
}
