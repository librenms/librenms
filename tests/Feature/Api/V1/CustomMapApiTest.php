<?php

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\CustomMap;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use JsonSchema\Validator;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

final class CustomMapApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const array JSON_API_HEADERS = ['Content-Type' => 'application/vnd.api+json', 'Accept' => 'application/vnd.api+json'];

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
    private function actingAsUserOf(Device ...$devices): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo(Permission::findOrCreate('api.access'));
        $user->devicesOwned()->attach(array_map(fn (Device $device) => $device->device_id, $devices));

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMap(array $attributes = []): CustomMap
    {
        return CustomMap::forceCreate(array_merge([ // @phpstan-ignore argument.type
            'name' => 'map', 'width' => '800px', 'height' => '600px',
            'newnodeconfig' => [], 'newedgeconfig' => [],
        ], $attributes));
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $map = $this->createMap(['name' => 'Backbone', 'menu_group' => 'Core']);
        $this->actingAsAdmin();

        $this->getJson("/api/v1/custom-maps/$map->custom_map_id")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertJsonPath('data.id', (string) $map->custom_map_id)
            ->assertJsonPath('data.type', 'custom-maps')
            ->assertJsonPath('data.attributes.name', 'Backbone')
            ->assertJsonPath('data.attributes.menuGroup', 'Core')
            ->assertJsonPath('data.links.self', route('api.v1.custom-maps.show', $map->custom_map_id));
    }

    public function testIndexIsPaginated(): void
    {
        $this->createMap(['name' => 'map-a']);
        $this->createMap(['name' => 'map-b']);
        $this->createMap(['name' => 'map-c']);
        $this->actingAsAdmin();

        $this->getJson('/api/v1/custom-maps?page[size]=2&page[number]=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.page.currentPage', 2)
            ->assertJsonPath('meta.page.total', 3);
    }

    public function testIndexOnlyListsAccessibleMaps(): void
    {
        $visibleDevice = Device::factory()->create();
        $hiddenDevice = Device::factory()->create();
        $visibleMap = $this->createMap(['name' => 'visible']);
        $visibleMap->nodes()->forceCreate(['device_id' => $visibleDevice->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);
        $hiddenMap = $this->createMap(['name' => 'hidden']);
        $hiddenMap->nodes()->forceCreate(['device_id' => $hiddenDevice->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);

        $this->actingAsUserOf($visibleDevice);

        $this->getJson('/api/v1/custom-maps')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $visibleMap->custom_map_id);
    }

    public function testShowRequiresAccessToTheMap(): void
    {
        $visibleDevice = Device::factory()->create();
        $hiddenDevice = Device::factory()->create();
        $visibleMap = $this->createMap(['name' => 'visible']);
        $visibleMap->nodes()->forceCreate(['device_id' => $visibleDevice->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);
        $hiddenMap = $this->createMap(['name' => 'hidden']);
        $hiddenMap->nodes()->forceCreate(['device_id' => $hiddenDevice->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);

        $this->actingAsUserOf($visibleDevice);

        $this->getJson("/api/v1/custom-maps/$visibleMap->custom_map_id")->assertOk();
        $this->getJson("/api/v1/custom-maps/$hiddenMap->custom_map_id")->assertForbidden();
    }

    public function testFilterAndSort(): void
    {
        $this->createMap(['name' => 'b-map', 'menu_group' => 'apifiltergroup']);
        $this->createMap(['name' => 'a-map', 'menu_group' => 'apifiltergroup']);
        $this->createMap(['name' => 'c-map', 'menu_group' => 'othergroup']);
        $this->actingAsAdmin();

        $names = fn (string $query) => array_column($this->getJson("/api/v1/custom-maps?$query")->assertOk()->json('data'), 'attributes');

        $sorted = array_column($names('filter[menuGroup]=apifiltergroup&sort=name'), 'name');
        $this->assertSame(['a-map', 'b-map'], $sorted);

        $this->assertCount(2, $names('filter[menuGroup]=apifiltergroup'));
        $this->assertCount(1, $names('filter[name][starts_with]=c-'));
    }

    public function testDocumentShapeIsFrozen(): void
    {
        $map = $this->createMap();
        $this->actingAsAdmin();

        $data = $this->getJson("/api/v1/custom-maps/$map->custom_map_id")->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'links'], array_keys($data));
        $this->assertSame([
            'name', 'menuGroup', 'width', 'height', 'nodeAlign', 'reverseArrows', 'edgeSeparation',
            'legend', 'background', 'createdAt', 'updatedAt',
        ], array_keys($data['attributes']));
        $this->assertSame(['x', 'y', 'steps', 'fontSize', 'hideInvalid', 'hideOverspeed', 'colours'], array_keys($data['attributes']['legend']));
        $this->assertSame(['type', 'data'], array_keys($data['attributes']['background']));
    }

    public function testCreateRequiresCreateAndUpdatePermission(): void
    {
        $denied = User::factory()->create();
        $denied->assignRole('user');
        $denied->givePermissionTo(Permission::findOrCreate('api.access'));

        $allowed = User::factory()->create();
        $allowed->assignRole('user');
        // store() delegates to update() to persist the initial settings, like the web UI.
        $allowed->givePermissionTo([
            Permission::findOrCreate('api.access'),
            Permission::findOrCreate('custom-map.create'),
            Permission::findOrCreate('custom-map.update'),
        ]);

        $payload = ['data' => ['type' => 'custom-maps', 'attributes' => ['name' => 'New map', 'width' => '800px', 'height' => '600px']]];

        Sanctum::actingAs($denied);
        $this->postJson('/api/v1/custom-maps', $payload, self::JSON_API_HEADERS)->assertForbidden();

        Sanctum::actingAs($allowed);
        $this->postJson('/api/v1/custom-maps', $payload, self::JSON_API_HEADERS)
            ->assertCreated()
            ->assertJsonPath('data.attributes.name', 'New map')
            ->assertHeader('Location');
    }

    public function testCreateValidatesRequiredAttributes(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/custom-maps', [
            'data' => ['type' => 'custom-maps', 'attributes' => ['menuGroup' => 'x']],
        ], self::JSON_API_HEADERS)->assertStatus(422);

        $this->postJson('/api/v1/custom-maps', [
            'data' => ['type' => 'custom-maps', 'attributes' => ['name' => 'x', 'width' => 'not-a-size', 'height' => '600px']],
        ], self::JSON_API_HEADERS)->assertStatus(422);
    }

    public function testLayoutRequiresAccessToTheMap(): void
    {
        $visibleDevice = Device::factory()->create();
        $hiddenDevice = Device::factory()->create();
        $visibleMap = $this->createMap(['name' => 'visible']);
        $visibleMap->nodes()->forceCreate(['device_id' => $visibleDevice->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);
        $hiddenMap = $this->createMap(['name' => 'hidden']);
        $hiddenMap->nodes()->forceCreate(['device_id' => $hiddenDevice->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);

        $this->actingAsUserOf($visibleDevice);

        $this->getJson("/api/v1/custom-maps/$visibleMap->custom_map_id/layout")->assertOk();
        $this->getJson("/api/v1/custom-maps/$hiddenMap->custom_map_id/layout")->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function nodePayload(array $overrides = []): array
    {
        return array_merge([
            'deviceId' => null, 'linkedMapId' => null, 'label' => 'n1', 'shape' => 'box',
            'icon' => null, 'image' => null, 'size' => 25, 'borderWidth' => 1,
            'font' => ['face' => 'arial', 'size' => 14, 'color' => '#343434'],
            'color' => ['background' => null, 'border' => null],
            'position' => ['x' => 0, 'y' => 0],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function edgePayload(array $overrides = []): array
    {
        return array_merge([
            'portId' => null, 'isReversed' => false, 'showPercentage' => true, 'showBandwidth' => true,
            'label' => '', 'fixedWidth' => null, 'style' => 'line',
            'font' => ['face' => 'arial', 'size' => 12, 'color' => '#343434', 'align' => 'horizontal'],
            'midpoint' => ['x' => 0, 'y' => 0],
        ], $overrides);
    }

    public function testLayoutUpdateCreatesNodesAndEdgesFromTempIds(): void
    {
        $device = Device::factory()->create();
        $map = $this->createMap();
        $this->actingAsAdmin();

        $response = $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [
            'nodes' => [
                $this->nodePayload(['tempId' => 'n1', 'deviceId' => $device->device_id, 'label' => 'core-sw1']),
                $this->nodePayload(['tempId' => 'n2', 'label' => 'core-sw2']),
            ],
            'edges' => [
                $this->edgePayload(['sourceNodeId' => 'n1', 'targetNodeId' => 'n2']),
            ],
        ], self::JSON_API_HEADERS)->assertOk();

        $this->assertCount(2, $response->json('meta.nodes'));
        $this->assertCount(1, $response->json('meta.edges'));
        $node1Id = $response->json('meta.nodes.0.id');
        $node2Id = $response->json('meta.nodes.1.id');
        $this->assertSame($node1Id, $response->json('meta.edges.0.sourceNodeId'));
        $this->assertSame($node2Id, $response->json('meta.edges.0.targetNodeId'));

        $this->assertSame(2, $map->nodes()->count());
        $this->assertSame(1, $map->edges()->count());
    }

    public function testLayoutUpdateReplacesTheWholeLayout(): void
    {
        $map = $this->createMap();
        $existingNode = $map->nodes()->forceCreate(array_merge(['label' => 'old', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]));
        $this->actingAsAdmin();

        $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [
            'nodes' => [$this->nodePayload(['id' => $existingNode->custom_map_node_id, 'label' => 'renamed'])],
            'edges' => [],
        ], self::JSON_API_HEADERS)->assertOk()->assertJsonPath('meta.nodes.0.label', 'renamed');

        $this->assertSame(1, $map->nodes()->count());

        // omitting the node entirely removes it
        $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [
            'nodes' => [],
            'edges' => [],
        ], self::JSON_API_HEADERS)->assertOk();

        $this->assertSame(0, $map->nodes()->count());
    }

    public function testLayoutUpdateRequiresNodesAndEdgesToBePresent(): void
    {
        $map = $this->createMap();
        $map->nodes()->forceCreate(['label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);
        $this->actingAsAdmin();

        // an empty body must not be silently treated as "clear everything"
        $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [], self::JSON_API_HEADERS)
            ->assertStatus(422);

        $this->assertSame(1, $map->nodes()->count());
    }

    public function testLayoutUpdateCanRewireAnEdgeAwayFromARemovedNode(): void
    {
        $map = $this->createMap();
        $oldNode = $map->nodes()->forceCreate(array_merge(['label' => 'old', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]));
        $keptNode = $map->nodes()->forceCreate(array_merge(['label' => 'kept', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]));
        $edge = $map->edges()->forceCreate(array_merge(['custom_map_node1_id' => $oldNode->custom_map_node_id, 'custom_map_node2_id' => $keptNode->custom_map_node_id, 'reverse' => 0, 'showpct' => 1, 'showbps' => 1, 'style' => 'line', 'text_face' => 'arial', 'text_size' => 12, 'text_colour' => '#000', 'text_align' => 'horizontal', 'mid_x' => 0, 'mid_y' => 0]));
        $this->actingAsAdmin();

        // $oldNode is omitted (and therefore removed), while the edge that used
        // to point at it is kept and rewired to a new node in the same request
        $response = $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [
            'nodes' => [
                $this->nodePayload(['id' => $keptNode->custom_map_node_id, 'label' => 'kept']),
                $this->nodePayload(['tempId' => 'n1', 'label' => 'new']),
            ],
            'edges' => [
                $this->edgePayload(['id' => $edge->custom_map_edge_id, 'sourceNodeId' => 'n1', 'targetNodeId' => $keptNode->custom_map_node_id]),
            ],
        ], self::JSON_API_HEADERS)->assertOk();

        $this->assertCount(1, $response->json('meta.edges'));
        $this->assertSame(1, $map->edges()->count());
    }

    public function testLayoutUpdateRequiresUpdatePermission(): void
    {
        $device = Device::factory()->create();
        $map = $this->createMap();
        $map->nodes()->forceCreate(['device_id' => $device->device_id, 'label' => 'n', 'style' => 'box', 'size' => 25, 'border_width' => 1, 'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000', 'x_pos' => 0, 'y_pos' => 0]);
        $this->actingAsUserOf($device);

        $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [
            'nodes' => [], 'edges' => [],
        ], self::JSON_API_HEADERS)->assertForbidden();
    }

    public function testResponsesMatchOpenApiSpecification(): void
    {
        $specification = Yaml::parseFile(resource_path('openapi/v1.yaml'), Yaml::PARSE_OBJECT_FOR_MAP);
        $map = $this->createMap(['name' => 'Backbone']);
        $this->actingAsAdmin();

        $responses = [
            ['/custom-maps', 'get', $this->getJson('/api/v1/custom-maps')->assertOk()],
            ['/custom-maps/{customMap}', 'get', $this->getJson("/api/v1/custom-maps/$map->custom_map_id")->assertOk()],
            ['/custom-maps/{customMap}/layout', 'get', $this->getJson("/api/v1/custom-maps/$map->custom_map_id/layout")->assertOk()],
            ['/custom-maps', 'post', $this->postJson('/api/v1/custom-maps', [
                'data' => ['type' => 'custom-maps', 'attributes' => ['name' => 'Created', 'width' => '800px', 'height' => '600px']],
            ], self::JSON_API_HEADERS)->assertCreated()],
            ['/custom-maps/{customMap}/layout', 'put', $this->putJson("/api/v1/custom-maps/$map->custom_map_id/layout", [
                'nodes' => [$this->nodePayload(['tempId' => 'n1'])],
                'edges' => [],
            ], self::JSON_API_HEADERS)->assertOk()],
        ];

        foreach ($responses as [$path, $method, $response]) {
            $this->assertMatchesOpenApiResponse($specification, $path, $method, $response);
        }
    }

    /** @param  TestResponse<Response>  $response */
    private function assertMatchesOpenApiResponse(\stdClass $specification, string $path, string $method, TestResponse $response): void
    {
        $status = (string) $response->getStatusCode();
        $mediaType = $response->headers->get('Content-Type');
        $definition = $specification->paths->{$path}->{$method}->responses->{$status};
        if (isset($definition->{'$ref'})) {
            $name = basename($definition->{'$ref'});
            $definition = $specification->components->responses->{$name};
        }
        $this->assertObjectHasProperty($mediaType, $definition->content, "$method $path ($status)");

        $schema = clone $definition->content->{$mediaType}->schema;
        $schema->components = $specification->components;
        $document = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        $validator = new Validator;
        $validator->validate($document, $schema);

        $this->assertSame([], $validator->getErrors(), sprintf('%s %s (%s): %s', strtoupper($method), $path, $status, json_encode($validator->getErrors())));
    }
}
