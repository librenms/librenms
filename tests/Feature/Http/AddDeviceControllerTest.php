<?php

namespace LibreNMS\Tests\Feature\Http;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Secret;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use LibreNMS\Data\Source\Icmp\Fping;
use LibreNMS\Data\Source\Icmp\FpingResponse;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Tests\DBTestCase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;

final class AddDeviceControllerTest extends DBTestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('device.create');
        $this->admin = User::factory()->admin()->create(['enabled' => 1]);
    }

    public function testNewSecretDataIsAJsonObjectWithoutDefaults(): void
    {
        // Alpine sets the fields by name, those are lost when a JSON array is posted
        $this->actingAs($this->admin)->get(route('device.add'))
            ->assertOk()
            ->assertViewHas('add_device_config', fn (array $config): bool => json_encode($config['methods']['proxmox-api']['formData']) === '{}'
                && json_encode($config['methods']['ipmi']['formData']) === '{}'
                && json_encode($config['methods']['snmp']['formData']) !== '{}');
    }

    public function testProxmoxTokenSecretMustBeAUuid(): void
    {
        $this->actingAs($this->admin)->postJson(route('device.add.store'), [
            'hostname' => 'pve.example.com',
            'polling_methods' => ['proxmox-api' => [
                'active' => 1,
                'secret_mode' => 'new',
                'secret_data' => ['token_id' => 'librenms@pve!monitoring', 'token_secret' => 'Not-A-Token!'],
            ]],
        ])->assertJsonValidationErrors('polling_methods.proxmox-api.secret_data.token_secret');

        $this->assertTrue(Validator::make(
            ['token_id' => 'librenms@pve!monitoring', 'token_secret' => '5b1d6f3e-7c2a-4e8b-9f10-2a3b4c5d6e7f'],
            SecretType::ProxmoxApi->definition()->rules(),
        )->passes());
    }

    public function testIndexProvidesDefaultDisplayTemplate(): void
    {
        LibrenmsConfig::set('device_display_default', '{{ $hostname }} - {{ $sysName }}');

        $this->actingAs($this->admin)->get(route('device.add'))
            ->assertOk()
            ->assertViewHas('default_display_template', '{{ $hostname }} - {{ $sysName }}')
            ->assertSee('name="display_template"', false)
            ->assertSee('id="secret-select-snmp"', false)
            ->assertSee('name="polling_methods[snmp][secret_id]"', false)
            ->assertSee('id="os-select"', false)
            ->assertSee(__('poller.validation_failed')); // add anyway dialog
    }

    public function testIndexPrefillsHostnameFromSearch(): void
    {
        $this->actingAs($this->admin)->get(route('device.add', ['hostname' => '198.51.100.30']))
            ->assertOk()
            ->assertViewHas('add_device_config', fn (array $config): bool => $config['hostname'] === '198.51.100.30');

        $this->withSession(['_old_input' => ['hostname' => 'corrected.example.test']])
            ->get(route('device.add', ['hostname' => '198.51.100.30']))
            ->assertViewHas('add_device_config', fn (array $config): bool => $config['hostname'] === 'corrected.example.test');
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('defaultMethodsProvider')]
    public function testIndexDefaultMethodsFollowConfiguration(bool $icmp, int $mtu, array $expected): void
    {
        LibrenmsConfig::set('icmp_check', $icmp);
        LibrenmsConfig::set('mtu_options.bytes', $mtu);

        $this->actingAs($this->admin)->get(route('device.add'))
            ->assertOk()
            ->assertViewHas('oldActiveMethods', $expected)
            ->assertViewHas('add_device_config', fn (array $config): bool => $config['active_methods'] === $expected
                && $config['active_tab'] === PollingMethodType::Snmp->value);
    }

    /**
     * @return array<string, array{bool, int, list<string>}>
     */
    public static function defaultMethodsProvider(): array
    {
        return [
            'icmp enabled, mtu disabled' => [true, 0, ['icmp', 'snmp']],
            'icmp enabled, mtu positive' => [true, 1500, ['icmp', 'mtu', 'snmp']],
            'icmp enabled, mtu negative' => [true, -1, ['icmp', 'snmp']],
            'icmp disabled, mtu positive' => [false, 1500, ['snmp']],
            'icmp disabled, mtu disabled' => [false, 0, ['snmp']],
        ];
    }

    public function testIndexRestoresPreviouslySelectedMethods(): void
    {
        LibrenmsConfig::set('icmp_check', true);
        LibrenmsConfig::set('mtu_options.bytes', 1500);
        $activeMethods = ['unix-agent', 'icmp'];

        $this->actingAs($this->admin)
            ->withSession(['_old_input' => ['active_methods' => $activeMethods, 'active_tab' => 'icmp']])
            ->get(route('device.add'))
            ->assertOk()
            ->assertViewHas('oldActiveMethods', $activeMethods)
            ->assertViewHas('add_device_config', fn (array $config): bool => $config['active_methods'] === $activeMethods
                && $config['active_tab'] === 'icmp');
    }

    public function testStoreWithoutCheckingSavesDeviceAndSettings(): void
    {
        [$default] = $this->defaultSecrets('public');
        $this->snmpBackend()->shouldNotReceive('get');

        $response = $this->store('unchecked.example.com', [
            'snmp' => [
                'validate' => '0',
                'settings' => ['transport' => 'udp', 'port' => '', 'port_association_mode' => 'ifName'],
            ],
        ], ['display_template' => '{{ $hostname }} ({{ $ip }})']);

        $device = Device::where('hostname', 'unchecked.example.com')->firstOrFail();
        $response->assertOk()->assertJson(['status' => 'ok', 'redirect' => route('device.overview', ['device' => $device->device_id])]);
        $this->assertSame('{{ $hostname }} ({{ $ip }})', $device->display_template);

        $snmp = $device->pollingMethod(PollingMethodType::Snmp);
        $this->assertNotNull($snmp);
        $this->assertSame(['transport' => 'udp', 'port_association_mode' => 'ifName'], $snmp->settings); // empty is left to the default
        $this->assertSame($default->id, $snmp->secret_id);
        $this->assertNull($snmp->last_check_successful);
    }

    public function testStoreWithoutCheckingOrCredentialsIsRejected(): void
    {
        LibrenmsConfig::set('snmp.default_credentials', []);

        $this->store('no-credentials.example.com', ['snmp' => ['validate' => '0']])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('exceptions.missing_secret', ['method' => 'SNMP']));

        $this->assertDatabaseMissing('devices', ['hostname' => 'no-credentials.example.com']);
    }

    public function testStoreUnreachableReturnsEachCredentialTried(): void
    {
        $this->defaultSecrets('public', 'private');
        $this->snmpBackend()->shouldReceive('get')->andReturn(new RawSnmpResponse('', 'Timeout', 1));

        $response = $this->store('unreachable.example.com', ['snmp' => ['validate' => '1']]);

        $reasons = [
            'SNMP v2c: No reply using credential "Default public"',
            'SNMP v2c: No reply using credential "Default private"',
            'SNMP v1: No reply using credential "Default public"',
            'SNMP v1: No reply using credential "Default private"',
        ];
        $response->assertStatus(422)
            ->assertJsonPath('status', 'unreachable')
            ->assertJsonPath('error_details', implode("\n", $reasons))
            ->assertJsonPath('errors.hostname.1', $reasons[0])
            ->assertJsonPath('errors.hostname.2', $reasons[1]);
        $this->assertStringContainsString('unreachable.example.com', $response->json('errors.hostname.0'));
        $this->assertDatabaseMissing('devices', ['hostname' => 'unreachable.example.com']);
    }

    public function testStoreWithExistingSecretOnlyTriesThatSecret(): void
    {
        $this->defaultSecrets('global-community');
        $secret = Secret::factory()->create([
            'secret_type' => SecretType::SnmpCommunity,
            'data' => ['community' => 'target-community'],
        ]);

        $tried = [];
        $this->snmpBackend()->shouldReceive('get')->andReturnUsing(function ($target, $oids, $config) use (&$tried) {
            $tried[] = "$config->version $config->community";

            return new RawSnmpResponse('', 'Timeout', 1);
        });

        $this->store('existing-secret.example.com', [
            'snmp' => ['validate' => '1', 'secret_mode' => 'existing', 'secret_id' => $secret->id],
        ])->assertStatus(422);

        $this->assertSame(['v2c target-community', 'v1 target-community'], $tried); // without a version a community is tried as v1 too
    }

    /** @param list<string> $expectedDescriptions */
    #[TestWith(['v3', ['Default v3']])]
    #[TestWith(['v1', ['Default public', 'Default private']])]
    #[TestWith(['v2c', ['Default public', 'Default private']])]
    public function testStoreOnlyProbesDefaultCredentialsForTheSelectedSnmpVersion(string $version, array $expectedDescriptions): void
    {
        [$first, $second] = $this->defaultSecrets('public', 'private');
        $v3 = Secret::factory()->create([
            'description' => 'Default v3',
            'secret_type' => SecretType::SnmpV3,
            'data' => ['authlevel' => 'noAuthNoPriv', 'authname' => 'poller'],
        ]);
        LibrenmsConfig::set('snmp.default_credentials', [$first->id, $v3->id, $second->id]);
        $this->snmpBackend()->shouldReceive('get')->times(count($expectedDescriptions))
            ->andReturn(new RawSnmpResponse('', 'Timeout', 1));

        $response = $this->store('192.0.2.42', ['snmp' => [
            'validate' => '1',
            'settings' => ['version' => $version],
        ]]);

        $reasons = array_map(fn (string $description): string => "SNMP $version: No reply using credential \"$description\"", $expectedDescriptions);
        $response->assertUnprocessable()
            ->assertJsonPath('status', 'unreachable')
            ->assertJsonPath('error_details', implode("\n", $reasons));
        $this->assertDatabaseMissing('devices', ['hostname' => '192.0.2.42']);
    }

    public function testStoreWithoutCheckingStillRejectsDuplicateIp(): void
    {
        [$default] = $this->defaultSecrets('public');
        Device::factory()->create(['hostname' => 'existing.example.com', 'ip' => '192.0.2.10']);
        $this->snmpBackend()->shouldNotReceive('get');
        $this->fping()->shouldNotReceive('ping');

        $this->store('192.0.2.10', [
            'icmp' => ['validate' => '0'],
            'snmp' => ['validate' => '0'],
        ])->assertStatus(422)->assertJsonPath('status', 'duplicate');

        $this->assertDatabaseMissing('devices', ['hostname' => '192.0.2.10']);

        // a unique IP is added without checking the methods
        $this->store('192.0.2.11', [
            'icmp' => ['validate' => '0'],
            'snmp' => ['validate' => '0'],
        ])->assertOk();

        $snmp = Device::where('hostname', '192.0.2.11')->firstOrFail()->pollingMethod(PollingMethodType::Snmp);
        $this->assertNotNull($snmp);
        $this->assertSame($default->id, $snmp->secret_id);
        $this->assertNull($snmp->last_check_successful);
    }

    public function testDuplicateCanBeAddedAnyway(): void
    {
        LibrenmsConfig::set('allow_duplicate_sysName', false);
        Device::factory()->create(['hostname' => 'existing.example.com', 'sysName' => 'router1']);
        $this->fping()->shouldReceive('ping')->andReturn(FpingResponse::artificialUp());

        $methods = ['icmp' => ['validate' => '1']];
        $this->store('ping.example.com', $methods, ['sysName' => 'router1'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'duplicate');

        // the duplicate checks are what add anyway (force_add) skips
        $this->store('ping.example.com', $methods, ['sysName' => 'router1', 'force_add' => 1])->assertOk();
        $this->assertDatabaseHas('devices', ['hostname' => 'ping.example.com', 'sysName' => 'router1']);
    }

    public function testDuplicateHostnameCanNotBeAddedAnyway(): void
    {
        Device::factory()->create(['hostname' => 'existing.example.com']);

        $response = $this->store('existing.example.com', ['icmp' => ['validate' => '0']], ['force_add' => 1])
            ->assertStatus(422);
        $this->assertNull($response->json('status'));
    }

    public function testForceAddSkipsAllChecks(): void
    {
        $this->defaultSecrets('public');
        $this->snmpBackend()->shouldNotReceive('get');
        $this->fping()->shouldNotReceive('ping');

        $this->store('forced.example.com', [
            'icmp' => ['validate' => '1'],
            'snmp' => ['validate' => '1'],
        ], ['force_add' => 1])->assertOk();

        $this->assertDatabaseHas('devices', ['hostname' => 'forced.example.com']);
    }

    public function testOnlyMethodsWithValidateCheckedAreChecked(): void
    {
        $this->defaultSecrets('public');
        $this->snmpBackend()->shouldNotReceive('get');
        $this->fping()->shouldReceive('ping')->once()->andReturn(FpingResponse::artificialUp('192.0.2.1'));

        $this->store('partial.example.com', [
            'icmp' => ['validate' => '1'],
            'snmp' => ['validate' => '0'],
        ])->assertOk();

        $device = Device::where('hostname', 'partial.example.com')->firstOrFail();
        $this->assertTrue($device->pollingMethod(PollingMethodType::Icmp)?->last_check_successful);
        $this->assertNull($device->pollingMethod(PollingMethodType::Snmp)?->last_check_successful);
    }

    public function testNewSecretRequiresSecretCreatePermission(): void
    {
        $user = User::factory()->create(['enabled' => 1]);
        $user->givePermissionTo('device.create');

        $this->actingAs($user)->postJson(route('device.add.store'), [
            'hostname' => 'no-secret-create.example.com',
            'polling_methods' => ['snmp' => [
                'active' => '1',
                'validate' => '0',
                'secret_mode' => 'new',
                'description' => 'Not Allowed',
                'secret_type' => 'snmp-community', 'secret_data' => ['community' => 'public'],
            ]],
        ])->assertForbidden();

        $this->assertDatabaseMissing('secrets', ['description' => 'Not Allowed']);
        $this->assertDatabaseMissing('devices', ['hostname' => 'no-secret-create.example.com']);
    }

    public function testNewSecretGetsUniqueDefaultDescription(): void
    {
        Secret::factory()->create(['description' => 'SNMP 127.0.0.10', 'secret_type' => SecretType::SnmpCommunity]);

        $this->store('127.0.0.10', ['snmp' => [
            'validate' => '0',
            'secret_mode' => 'new',
            'description' => '',
            'secret_type' => 'snmp-community', 'secret_data' => ['community' => 'y'],
        ]])->assertOk();

        $this->assertDatabaseHas('secrets', ['description' => 'SNMP 127.0.0.10 (2)']);
    }

    public function testSecretOfAnotherTypeIsAnErrorOfTheMethod(): void
    {
        $ipmi = Secret::factory()->create(['description' => 'add ipmi', 'secret_type' => SecretType::Ipmi, 'data' => ['username' => 'admin']]);

        // the error is for the method, so the form shows it on its tab
        $this->store('wrong-type.example.com', ['snmp' => [
            'validate' => '0',
            'secret_mode' => 'existing',
            'secret_id' => $ipmi->id,
        ]])->assertUnprocessable()->assertJsonValidationErrors(['polling_methods.snmp.secret_id']);

        $this->assertDatabaseMissing('devices', ['hostname' => 'wrong-type.example.com']);
    }

    public function testIndexShowsAutomaticAndAllSnmpVersions(): void
    {
        $response = $this->actingAs($this->admin)->get(route('device.add'))->assertOk();
        $snmp = collect($response->viewData('availableMethods'))->firstWhere('type', 'snmp');
        $field = collect($snmp['settings_fields'])->firstWhere('key', 'version');

        $response->assertSee('<option value="">Automatic</option>', false);
        $this->assertSame(['v1' => 'v1', 'v2c' => 'v2c', 'v3' => 'v3'], $field['options']);
        $this->assertNull($field['visible_if_expression']);
    }

    #[TestWith(['v3', SecretType::SnmpCommunity, 'SNMP v3 requires a secret of type SNMP v3.'])]
    #[TestWith(['v1', SecretType::SnmpV3, 'SNMP v1 requires a secret of type SNMP v1/v2c Community.'])]
    public function testStoreRejectsASnmpVersionThatDoesNotMatchTheSelectedSecret(string $version, SecretType $secretType, string $message): void
    {
        $secret = Secret::factory()->create(['secret_type' => $secretType]);

        $this->store('snmp-version-mismatch.example.com', ['snmp' => [
            'validate' => '0',
            'settings' => ['version' => $version],
            'secret_mode' => 'existing',
            'secret_id' => $secret->id,
        ]], ['force_add' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['polling_methods.snmp.settings.version' => $message]);

        $this->assertDatabaseMissing('devices', ['hostname' => 'snmp-version-mismatch.example.com']);
    }

    public function testStoreAcceptsAnExistingSnmpV3SecretWithV3Selected(): void
    {
        $secret = Secret::factory()->create([
            'secret_type' => SecretType::SnmpV3,
            'data' => ['authlevel' => 'noAuthNoPriv', 'authname' => 'poller'],
        ]);

        $this->store('192.0.2.41', ['snmp' => [
            'validate' => '0',
            'settings' => ['version' => 'v3'],
            'secret_mode' => 'existing',
            'secret_id' => $secret->id,
        ]])->assertOk();

        $device = Device::where('hostname', '192.0.2.41')->firstOrFail();
        $this->assertSame($secret->id, $device->pollingMethod(PollingMethodType::Snmp)?->secret_id);
    }

    #[TestWith(['v3', 'snmp-v3', 'snmp-community'])]
    #[TestWith(['v1', 'snmp-community', 'snmp-v3'])]
    #[TestWith(['v2c', 'snmp-community', 'snmp-v3'])]
    public function testStoreUsesDefaultCredentialsMatchingTheSelectedSnmpVersion(string $version, string $matchingType, string $otherType): void
    {
        $secrets = [
            'snmp-community' => Secret::factory()->create([
                'secret_type' => SecretType::SnmpCommunity,
                'data' => ['community' => 'public'],
            ]),
            'snmp-v3' => Secret::factory()->create([
                'secret_type' => SecretType::SnmpV3,
                'data' => ['authlevel' => 'noAuthNoPriv', 'authname' => 'poller'],
            ]),
        ];
        LibrenmsConfig::set('snmp.default_credentials', [$secrets[$otherType]->id, $secrets[$matchingType]->id]);

        $this->store('192.0.2.40', ['snmp' => [
            'validate' => '0',
            'settings' => ['version' => $version],
        ]])->assertOk();

        $device = Device::where('hostname', '192.0.2.40')->firstOrFail();
        $snmp = $device->pollingMethod(PollingMethodType::Snmp);
        $this->assertNotNull($snmp);
        $this->assertSame($secrets[$matchingType]->id, $snmp->secret_id);
        $this->assertSame($version === 'v3' ? [] : ['version' => $version], $snmp->settings);
    }

    public function testStoreRequiresAPollingMethod(): void
    {
        $this->actingAs($this->admin)->postJson(route('device.add.store'), [
            'hostname' => 'no-methods.example.com',
            'polling_methods' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['polling_methods' => 'At least one polling method is required']);

        $this->actingAs($this->admin)->postJson(route('device.add.store'), [
            'hostname' => 'inactive-methods.example.com',
            'polling_methods' => ['snmp' => ['active' => 0]],
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['polling_methods']]);

        $this->assertDatabaseMissing('devices', ['hostname' => 'inactive-methods.example.com']);
    }

    public function testStoreRejectsLongDisplayTemplate(): void
    {
        $this->store('display-test.example.com', ['snmp' => ['validate' => '0']], ['display_template' => str_repeat('a', 129)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['display_template']);
    }

    public function testStoreDoesNotLeakUnexpectedExceptionMessages(): void
    {
        $this->fping()->shouldReceive('ping')->andThrow(new \RuntimeException('SQLSTATE[23000] secret details'));

        $response = $this->store('127.0.0.12', ['icmp' => ['validate' => '1']]);

        $response->assertStatus(422);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    /**
     * @param  array<string, array<string, mixed>>  $methods  method type => form data, all active
     * @param  array<string, mixed>  $extra
     * @return TestResponse<JsonResponse>
     */
    private function store(string $hostname, array $methods, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('device.add.store'), [
            'hostname' => $hostname,
            'poller_group' => 0,
            'polling_methods' => array_map(fn (array $data) => ['active' => '1', 'secret_mode' => 'default', ...$data], $methods),
            ...$extra,
        ]);
    }

    /**
     * Create SNMP v2c default credentials, in order.
     *
     * @return Secret[]
     */
    private function defaultSecrets(string ...$communities): array
    {
        $secrets = array_map(fn (string $community) => Secret::factory()->create([
            'description' => "Default $community",
            'secret_type' => SecretType::SnmpCommunity,
            'data' => ['community' => $community],
        ]), $communities);
        LibrenmsConfig::set('snmp.default_credentials', array_map(fn (Secret $secret) => $secret->id, $secrets));

        return $secrets;
    }

    private function snmpBackend(): MockInterface
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $this->app->instance(SnmpBackendInterface::class, $backend);

        return $backend;
    }

    private function fping(): MockInterface
    {
        $fping = Mockery::mock(Fping::class);
        $this->app->instance(Fping::class, $fping);

        return $fping;
    }
}
