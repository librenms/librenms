<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Http\Middleware\EnforceJsonApi;
use App\Http\Middleware\FormatJsonApiError;
use App\Models\AlertRule;
use App\Models\AlertTemplate;
use App\Models\AlertTemplateMap;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\IsisAdjacency;
use App\Models\Location;
use App\Models\Port;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use JsonSchema\Validator;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Yaml\Yaml;

/**
 * Behaviour shared by every v1 endpoint: enabling, authentication, authorization and error documents.
 */
final class ApiV1Test extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/devices';

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithPermissions(array $permissions, ?string $role = 'user'): User
    {
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole(Role::findOrCreate($role));
        }
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }

        return $user;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function errors(Response $response): array
    {
        return json_decode((string) $response->getContent(), true)['errors'];
    }

    public function testHealthDoesNotRequireApiAccess(): void
    {
        $this->getJson('/api/v1/health')->assertOk();
    }

    public function testResponsesMatchOpenApiSpecification(): void
    {
        $specification = Yaml::parseFile(resource_path('openapi/v1.yaml'), Yaml::PARSE_OBJECT_FOR_MAP);
        $port = Port::factory()->for(Device::factory()->state([
            'last_polled' => now(),
            'uptime' => 3600,
            'last_polled_timetaken' => 0.25,
        ]))->create(['ifSpeed' => 1000000000, 'ifVlan' => '12', 'poll_time' => now()->timestamp]);
        $adjacency = IsisAdjacency::factory()->create([
            'device_id' => $port->device_id,
            'port_id' => $port->port_id,
            'ifIndex' => $port->ifIndex,
        ]);
        $location = Location::factory()->create(['lat' => 51.5, 'lng' => -0.125]);
        $port->device->update(['location_id' => $location->id]);
        $unlocated = Device::factory()->create(['location_id' => null]);
        $group = DeviceGroup::factory()->create();
        $group->devices()->attach($port->device_id);
        $rule = AlertRule::factory()->create(['builder' => ['condition' => 'AND', 'rules' => []]]);
        $bareRule = AlertRule::factory()->create();
        $rule->devices()->attach($port->device_id);
        $rule->groups()->attach($group->id);
        $rule->locations()->attach($location->id);
        $template = AlertTemplate::factory()->create();
        AlertTemplateMap::create(['alert_rule_id' => $rule->id, 'alert_templates_id' => $template->id]);
        $token = User::factory()->admin()->create()->createToken('openapi')->plainTextToken;
        $headers = ['Authorization' => 'Bearer ' . $token];

        $responses = [
            ['/health', $this->getJson('/api/v1/health')->assertOk()],
            ['/system', $this->getJson('/api/v1/system')->assertUnauthorized()],
            ['/system', $this->getJson('/api/v1/system', $headers)->assertOk()],
            ['/devices', $this->getJson('/api/v1/devices?page[size]=0', $headers)->assertBadRequest()],
            ['/devices', $this->getJson('/api/v1/devices?page[size]=2', $headers)->assertOk()],
            ['/devices/{device}/ports', $this->getJson("/api/v1/devices/$port->device_id/ports", $headers)->assertOk()],
            ['/devices/{device}/groups', $this->getJson("/api/v1/devices/$port->device_id/groups", $headers)->assertOk()],
            ['/ports', $this->getJson('/api/v1/ports?include=device&fields[ports]=name,device', $headers)->assertOk()],
            ['/ports/{port}/device', $this->getJson("/api/v1/ports/$port->port_id/device", $headers)->assertOk()],
            ['/devices', $this->getJson('/api/v1/devices?include=location', $headers)->assertOk()],
            ['/devices/{device}/location', $this->getJson("/api/v1/devices/$port->device_id/location", $headers)->assertOk()],
            ['/devices/{device}/location', $this->getJson("/api/v1/devices/$unlocated->device_id/location", $headers)->assertOk()],
            ['/device-groups', $this->getJson('/api/v1/device-groups', $headers)->assertOk()],
            ['/device-groups/{deviceGroup}/devices', $this->getJson("/api/v1/device-groups/$group->id/devices", $headers)->assertOk()],
            ['/locations', $this->getJson('/api/v1/locations', $headers)->assertOk()],
            ['/locations/{location}/devices', $this->getJson("/api/v1/locations/$location->id/devices", $headers)->assertOk()],
            ['/alert-rules', $this->getJson('/api/v1/alert-rules?include=alertTemplate', $headers)->assertOk()],
            ['/alert-rules/{alertRule}/devices', $this->getJson("/api/v1/alert-rules/$rule->id/devices", $headers)->assertOk()],
            ['/alert-rules/{alertRule}/groups', $this->getJson("/api/v1/alert-rules/$rule->id/groups", $headers)->assertOk()],
            ['/alert-rules/{alertRule}/locations', $this->getJson("/api/v1/alert-rules/$rule->id/locations", $headers)->assertOk()],
            ['/alert-rules/{alertRule}/alert-template', $this->getJson("/api/v1/alert-rules/$rule->id/alert-template", $headers)->assertOk()],
            ['/alert-rules/{alertRule}/alert-template', $this->getJson("/api/v1/alert-rules/$bareRule->id/alert-template", $headers)->assertOk()],
            ['/alert-templates', $this->getJson('/api/v1/alert-templates', $headers)->assertOk()],
            ['/alert-templates/{alertTemplate}/alert-rules', $this->getJson("/api/v1/alert-templates/$template->id/alert-rules", $headers)->assertOk()],
        ];

        foreach ($responses as [$path, $response]) {
            $this->assertMatchesOpenApiResponse($specification, $path, $response);
        }

        $resources = [
            ['Device', '/devices/{device}', "/devices/$port->device_id"],
            ['Port', '/ports/{port}', "/ports/$port->port_id"],
            ['IsisAdjacency', '/routing/isis-adjacencies/{isisAdjacency}', "/routing/isis-adjacencies/$adjacency->id"],
            ['DeviceGroup', '/device-groups/{deviceGroup}', "/device-groups/$group->id"],
            ['Location', '/locations/{location}', "/locations/$location->id"],
            ['AlertRule', '/alert-rules/{alertRule}', "/alert-rules/$rule->id"],
            ['AlertTemplate', '/alert-templates/{alertTemplate}', "/alert-templates/$template->id"],
        ];
        foreach ($resources as [$schema, $path, $uri]) {
            $response = $this->getJson('/api/v1' . $uri, $headers)->assertOk();
            $this->assertMatchesOpenApiResponse($specification, $path, $response);
            $this->assertEqualsCanonicalizing(
                array_keys(get_object_vars($specification->components->schemas->{$schema}->properties->attributes->properties)),
                array_keys($response->json('data.attributes')),
                "Documented attributes for $schema"
            );
        }
    }

    /**
     * Relationship routes come from the resources, the specification test covers their paths.
     */
    public function testRelationshipsMatchTheirRoutesAndModels(): void
    {
        $request = Request::create('/');
        $relationships = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! $route->named('api.v1.*') || ! isset($route->defaults['relationship'])) {
                continue;
            }

            $resource = $route->defaults['resource'];
            $relationship = $resource::relationship($route->defaults['relationship']);
            $parent = new $resource::$model;
            $relation = $parent->{$relationship->name}();
            $description = $resource . ' ' . $relationship->name;
            $relationships++;

            $this->assertSame('api.v1.' . new $resource($parent)->toType($request) . ".$relationship->name", $route->getName(), "Route name of $description");
            $this->assertInstanceOf($relationship->resource::$model, $relation->getRelated(), "Related model of $description");
            $this->assertSame($relationship->toMany, ! $relation instanceof BelongsTo && ! $relation instanceof HasOne && ! $relation instanceof HasOneThrough, "Cardinality of $description");
        }

        $this->assertGreaterThan(0, $relationships);
    }

    public function testEveryResourceSetsItsModel(): void
    {
        foreach (glob(app_path('Http/Resources/Api/V1/*Resource.php')) as $file) {
            $resource = 'App\\Http\\Resources\\Api\\V1\\' . basename($file, '.php');
            if (new \ReflectionClass($resource)->isAbstract()) {
                continue;
            }

            $this->assertTrue(isset($resource::$model), "$resource sets \$model");
        }
    }

    /** @param  TestResponse<Response>  $response */
    private function assertMatchesOpenApiResponse(\stdClass $specification, string $path, TestResponse $response): void
    {
        $status = (string) $response->getStatusCode();
        $mediaType = $response->headers->get('Content-Type');
        $definition = $specification->paths->{$path}->get->responses->{$status};
        if (isset($definition->{'$ref'})) {
            $name = basename($definition->{'$ref'});
            $definition = $specification->components->responses->{$name};
        }
        $this->assertObjectHasProperty($mediaType, $definition->content, "GET $path ($status)");

        $schema = clone $definition->content->{$mediaType}->schema;
        $schema->components = $specification->components;
        $document = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        $validator = new Validator;
        $validator->validate($document, $schema);

        $this->assertSame([], $validator->getErrors(), sprintf('GET %s (%s): %s', $path, $status, json_encode($validator->getErrors())));
    }

    public function testUnhealthyIsGenericServiceUnavailable(): void
    {
        Event::listen(DiagnosingHealth::class, fn (): never => throw new \RuntimeException('database password is wrong'));

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('errors.0.detail', 'A required service is unavailable.')
            ->assertDontSee('password');
    }

    public function testMissingTokenIsJsonApiError(): void
    {
        $this->getJson(self::URI)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', EnforceJsonApi::CONTENT_TYPE)
            ->assertJsonMissingPath('message')
            ->assertJsonPath('errors.0.status', '401');
    }

    public function testApiAccessPermissionIsRequired(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['device.viewAll']));

        $this->getJson('/api/v1/system')
            ->assertForbidden()
            ->assertJsonPath('errors.0.status', '403');
        $this->getJson(self::URI)->assertForbidden();
    }

    public function testResourceRequiresViewAny(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['api.access'], role: null));

        $this->getJson('/api/v1/system')->assertOk();
        $this->getJson(self::URI)
            ->assertForbidden()
            ->assertJsonPath('errors.0.status', '403');
    }

    public function testDisabledApiIsNotFound(): void
    {
        LibrenmsConfig::set('api.v1.enabled', false);

        $this->getJson('/api/v1/health')
            ->assertNotFound()
            ->assertJsonPath('errors.0.status', '404');
        $this->getJson('/api/v1/health?unknown=1')->assertNotFound();
        $this->get('/api/v1/health', ['Accept' => 'application/vnd.api+json; ext="https://example.com/ext"'])->assertNotFound();
    }

    public function testUnknownEndpointIsJsonApiNotFound(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/v1/unknown')
            ->assertNotFound()
            ->assertHeader('Content-Type', EnforceJsonApi::CONTENT_TYPE)
            ->assertJsonPath('errors.0.status', '404');
    }

    public function testUnsupportedMethodIsJsonApiError(): void
    {
        $device = Device::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, ['data' => []])->assertStatus(405)->assertJsonPath('errors.0.status', '405');
        $this->deleteJson(self::URI . '/' . $device->device_id)->assertStatus(405);
        $this->assertDatabaseHas('devices', ['device_id' => $device->device_id]);
    }

    public function testUnsupportedQueryParametersAreBadRequests(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $parameters = [
            'sort=unknown' => 'sort',
            'filter[unknown]=1' => 'filter[unknown]',
            'filter[os][unknown]=1' => 'filter[os]',
            'filter[os][eq]=ios&filter[os][like]=x' => 'filter[os]',
            'sort=--hostname' => 'sort',
            'filter[isUp]=maybe' => 'filter[isUp]',
            'include=ports' => 'include',
            'page[size]=100000' => 'page[size]',
            'page[number]=0' => 'page[number]',
            'page=2' => 'page',
        ];

        foreach ($parameters as $query => $parameter) {
            $this->getJson(self::URI . '?' . $query)
                ->assertStatus(400)
                ->assertJsonPath('errors.0.status', '400')
                ->assertJsonPath('errors.0.source.parameter', $parameter);
        }
    }

    public function testUnknownLowercaseQueryParametersAreBadRequests(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '?sorts=hostname')
            ->assertStatus(400)
            ->assertJsonPath('errors.0.source.parameter', 'sorts');

        // implementation specific names must contain a character other than a-z
        $this->getJson(self::URI . '?customParameter=1')->assertOk();
    }

    public function testAcceptNegotiation(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $acceptable = [
            'application/vnd.api+json',
            'application/vnd.api+json; profile="https://example.com/profile"',
            'application/vnd.api+json; profile="https://example.com/p;v=1,2 https://example.com/other"',
            'application/vnd.api+json;q=0.9',
            'application/vnd.api+json; ext="https://example.com/ext", application/vnd.api+json',
            'application/json',
            '*/*',
        ];
        foreach ($acceptable as $accept) {
            $this->get(self::URI, ['Accept' => $accept])->assertOk();
        }

        foreach (['application/vnd.api+json; ext="https://example.com/ext"', 'application/vnd.api+json; charset=utf-8'] as $accept) {
            $this->get(self::URI, ['Accept' => $accept])
                ->assertStatus(406)
                ->assertHeader('Content-Type', EnforceJsonApi::CONTENT_TYPE)
                ->assertJsonPath('errors.0.status', '406');
        }
    }

    public function testRequestBodiesMustBeJsonApi(): void
    {
        $send = fn (string $contentType): int => (new EnforceJsonApi)->handle(
            Request::create('/api/v1/test', 'POST', server: ['CONTENT_TYPE' => $contentType], content: '{"data":{}}'),
            fn () => response()->noContent(),
        )->getStatusCode();

        $this->assertSame(204, $send('application/vnd.api+json'));
        $this->assertSame(204, $send('application/vnd.api+json; profile="https://example.com/profile"'));

        foreach (['application/json', 'application/vnd.api+json; ext="https://example.com/ext"', 'application/vnd.api+json; charset=utf-8', ''] as $contentType) {
            try {
                $send($contentType);
                $this->fail("$contentType was accepted");
            } catch (HttpException $e) {
                $this->assertSame(415, $e->getStatusCode(), $contentType);
            }
        }
    }

    public function testDocumentsHaveTopLevelMembers(): void
    {
        $device = Device::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $device->device_id)
            ->assertJsonPath('jsonapi.version', '1.1')
            ->assertJsonPath('links.self', url(self::URI . '/' . $device->device_id));
        $this->getJson(self::URI . '?sort=hostname')
            ->assertJsonPath('jsonapi.version', '1.1')
            ->assertJsonPath('links.self', url(self::URI . '?sort=hostname'));
        $this->getJson('/api/v1/system')
            ->assertJsonPath('jsonapi.version', '1.1')
            ->assertJsonPath('links.self', url('/api/v1/system'));
        $this->getJson('/api/v1/health')->assertJsonPath('jsonapi.version', '1.1');
        $this->getJson(self::URI . '/999999')->assertJsonPath('jsonapi.version', '1.1');
    }

    public function testOtherErrorsAreJsonApiErrors(): void
    {
        $middleware = new FormatJsonApiError;
        $request = Request::create('/api/v1/test');
        config(['app.debug' => false]);

        $clientError = $middleware->handle($request, fn () => response()->json(['message' => 'Missing repository key.'], 400));
        $this->assertSame([['status' => '400', 'title' => 'Bad Request', 'detail' => 'Missing repository key.']], $this->errors($clientError));

        $serverError = $middleware->handle($request, fn () => response()->json(['message' => 'SQLSTATE secret details'], 500));
        $this->assertSame([['status' => '500', 'title' => 'Internal Server Error', 'detail' => 'An unexpected error occurred.']], $this->errors($serverError));

        $jsonApiError = response()->json(['errors' => [['status' => '409', 'title' => 'Conflict', 'detail' => 'Kept as is.']]], 409);
        $this->assertSame($jsonApiError, $middleware->handle($request, fn () => $jsonApiError));

        $throttled = $middleware->handle($request, fn () => response()->json(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '42']));
        $this->assertSame('429', $this->errors($throttled)[0]['status']);
        $this->assertSame('42', $throttled->headers->get('Retry-After'));

        $rendered = $middleware->handle($request, fn () => response()->json(['message' => 'Not here.'], 405, ['Allow' => 'GET, HEAD']));
        $this->assertSame([['status' => '405', 'title' => 'Method Not Allowed', 'detail' => 'Not here.']], $this->errors($rendered));
        $this->assertSame('GET, HEAD', $rendered->headers->get('Allow'));

        $thrown = $middleware->handle($request, fn (): never => throw new HttpException(405, 'Not here.', null, ['Allow' => 'GET']));
        $this->assertSame([['status' => '405', 'title' => 'Method Not Allowed', 'detail' => 'Not here.']], $this->errors($thrown));
        $this->assertSame('GET', $thrown->headers->get('Allow'));
    }

    public function testServerErrorsKeepDebugDetailsWhenDebugging(): void
    {
        config(['app.debug' => true]);
        $original = response()->json(['message' => 'Something broke'], 500);

        $this->assertSame($original, (new FormatJsonApiError)->handle(Request::create('/api/v1/test'), fn () => $original));
    }

    public function testValidationErrorsPointToAttributes(): void
    {
        $exception = ValidationException::withMessages(['name' => 'The name field is required.', 'tags.0' => 'Invalid tag.']);
        $response = (new FormatJsonApiError)->handle(Request::create('/api/v1/test'), fn () => response()->json([], 422)->withException($exception));

        $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
        $this->assertSame(['/name', '/tags/0'], array_column(array_column($this->errors($response), 'source'), 'pointer'));
    }

    public function testUnknownRecordIsJsonApiNotFound(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/999999')
            ->assertNotFound()
            ->assertJsonPath('errors.0.status', '404');
    }
}
