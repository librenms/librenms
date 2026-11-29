<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Http\Controllers\Device\EditRoutingController;
use App\Models\BgpPeer;
use App\Models\Device;
use App\Models\Vrf as VrfModel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Modules\Vrf;
use LibreNMS\OS;
use LibreNMS\OS\Shared\Cisco;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Util\Oid;
use Mockery;

final class VrfContextSettingTest extends InMemoryDbTestCase
{
    public function testExistingContextsKeepTheirIndividualSetting(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $vrf = VrfModel::factory()->for($device)->create([
            'vrf_oid' => '1',
            'vrf_name' => 'blue',
            'context_name' => 'ctx-blue',
            'context_verified' => true,
            'context_enabled' => true,
        ]);
        BgpPeer::factory()->for($device)->create(['context_name' => 'ctx-blue']);
        $module = new VrfContextSettingTestVrf;
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($device);
        $os->shouldReceive('discoverVrfs')->andReturnUsing(fn () => collect([
            new VrfModel(['vrf_oid' => '1', 'vrf_name' => 'blue', 'context_name' => 'ctx-blue', 'mplsVpnVrfDescription' => '']),
        ]));
        $os->shouldReceive('discoverVrfPorts')->andReturn(collect());

        $this->assertSame(['', 'ctx-blue'], $device->getVrfContexts());
        $module->discover($os);

        $this->assertSame(['ctx-blue'], $module->probed);
        $this->assertTrue($vrf->fresh()->context_verified);
        $this->assertTrue($vrf->fresh()->context_enabled);
        $this->assertSame(['', 'ctx-blue'], $device->getVrfContexts());

        $vrf->update(['context_enabled' => false]);
        $device->unsetRelation('vrfs');
        $this->assertSame([''], $device->getVrfContexts());
        $this->assertSame(['ctx-blue'], $device->getSkippedVrfContexts());
        (new VrfContextSettingTestSync)->sync($device);
        $this->assertSame(1, $device->bgppeers()->count());

        $vrf->update(['context_enabled' => true]);
        $device->unsetRelation('vrfs');
        $module->discover($os);
        $this->assertSame(['ctx-blue', 'ctx-blue'], $module->probed);
        $this->assertSame(['', 'ctx-blue'], $device->getVrfContexts());
    }

    public function testNewContextsAreEnabledAndCanBeDisabledIndividually(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($device);
        $os->shouldReceive('discoverVrfs')->andReturnUsing(fn () => collect([
            new VrfModel(['vrf_oid' => '1', 'vrf_name' => 'blue', 'context_name' => 'ctx-blue', 'mplsVpnVrfDescription' => '']),
        ]));
        $os->shouldReceive('discoverVrfPorts')->andReturn(collect());
        $module = new VrfContextSettingTestVrf;

        $module->discover($os);
        $this->assertTrue($device->vrfs()->sole()->context_verified);
        $this->assertTrue($device->vrfs()->sole()->context_enabled);
        $this->assertSame(['ctx-blue'], $module->probed);
        $this->assertSame(['', 'ctx-blue'], $device->getVrfContexts());

        $device->vrfs()->sole()->update(['context_enabled' => false]);
        $device->unsetRelation('vrfs');
        $module->discover($os);
        $this->assertFalse($device->vrfs()->sole()->context_enabled);
        $this->assertSame(['ctx-blue'], $module->probed);
        $this->assertSame(['ctx-blue'], $device->getSkippedVrfContexts());

        $device->vrfs()->sole()->update(['context_enabled' => true]);
        $device->unsetRelation('vrfs');
        $module->discover($os);
        $this->assertTrue($device->vrfs()->sole()->context_verified);
        $this->assertTrue($device->vrfs()->sole()->context_enabled);
        $this->assertSame(['ctx-blue', 'ctx-blue'], $module->probed);
        $this->assertSame(['', 'ctx-blue'], $device->getVrfContexts());
    }

    public function testCiscoVplsContextsWithoutRouteDistinguishersAreNotAssignedByDiscovery(): void
    {
        $device = Device::factory()->create(['os' => 'ios']);
        VrfModel::factory()->for($device)->create([
            'vrf_oid' => '1', 'vrf_name' => 'existing', 'context_name' => 'vpls_existing',
            'context_enabled' => false, 'context_verified' => false,
        ]);
        VrfModel::factory()->for($device)->create([
            'vrf_oid' => VrfModel::contextOnlyOid('vpls_manual'), 'vrf_name' => 'manual',
            'context_name' => 'vpls_manual', 'context_manual' => true, 'vrf_manual' => true,
            'context_enabled' => true,
        ]);
        $controller = Mockery::mock(EditRoutingController::class)->makePartial();
        $controller->shouldReceive('authorize')->once();
        $response = $controller->updateVrf(
            Request::create('/', 'PATCH', ['context_enabled' => true]),
            $device,
            $device->vrfs()->where('vrf_name', 'existing')->sole(),
        );
        $this->assertSame('waiting', $response->getData(true)['status']);

        $mapping = [
            (string) Oid::encodeString('vpls_existing') => 'existing',
            (string) Oid::encodeString('normal') => 'normal',
            (string) Oid::encodeString('VPLS_upper') => 'upper',
            (string) Oid::encodeString('vpls_manual') => 'manual',
            (string) Oid::encodeString('vpls_unlisted') => 'unlisted',
            (string) Oid::encodeString('vpls_alternate') => 'alternate',
            (string) Oid::encodeString('regular') => 'alternate',
            (string) Oid::encodeString('vpls_with_rd') => 'with-rd',
            (string) Oid::encodeString('vpls_empty_rd') => 'empty-rd',
        ];
        $response = Mockery::mock(SnmpResponse::class);
        $response->shouldReceive('throwIfConnectionError')->andReturnSelf();
        $response->shouldReceive('pluck')->with('cContextMappingVrfName')->andReturn($mapping);
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('hideMib', 'numericIndex')->andReturnSelf();
        $query->shouldReceive('walk')->with('CISCO-CONTEXT-MAPPING-MIB::cContextMappingVrfName')->andReturn($response);
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $cisco = new VrfContextSettingTestCisco;
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($device);
        $os->shouldReceive('discoverVrfs')->andReturnUsing(fn () => $cisco->mapContexts(collect([
            new VrfModel(['vrf_oid' => '1', 'vrf_name' => 'existing']),
            new VrfModel(['vrf_oid' => '2', 'vrf_name' => 'normal']),
            new VrfModel(['vrf_oid' => '3', 'vrf_name' => 'upper']),
            new VrfModel(['vrf_oid' => '4', 'vrf_name' => 'manual']),
            new VrfModel(['vrf_oid' => '5', 'vrf_name' => 'alternate']),
            new VrfModel(['vrf_oid' => '6', 'vrf_name' => 'with-rd', 'mplsVpnVrfRouteDistinguisher' => '65000:1']),
            new VrfModel(['vrf_oid' => '7', 'vrf_name' => 'empty-rd', 'mplsVpnVrfRouteDistinguisher' => '']),
        ])));
        $os->shouldReceive('discoverVrfPorts')->andReturn(collect());
        $module = new VrfContextSettingTestVrf;

        $module->discover($os);
        $vrfs = $device->vrfs()->get()->keyBy('vrf_name');
        $this->assertNull($vrfs['existing']->context_name);
        $this->assertFalse($vrfs['existing']->context_verified);
        $this->assertTrue($vrfs['existing']->context_enabled);
        $this->assertNull($vrfs['unlisted']->context_name);
        $this->assertSame('normal', $vrfs['normal']->context_name);
        $this->assertSame('VPLS_upper', $vrfs['upper']->context_name);
        $this->assertSame('vpls_manual', $vrfs['manual']->context_name);
        $this->assertSame('regular', $vrfs['alternate']->context_name);
        $this->assertSame('vpls_with_rd', $vrfs['with-rd']->context_name);
        $this->assertNull($vrfs['empty-rd']->context_name);
        $this->assertEqualsCanonicalizing(['normal', 'VPLS_upper', 'vpls_manual', 'regular', 'vpls_with_rd'], $module->probed);

        $device->unsetRelation('vrfs');
        $module->probed = [];
        $module->discover($os);
        $this->assertNull($device->vrfs()->where('vrf_name', 'existing')->sole()->context_name);
        $this->assertContains('vpls_manual', $module->probed);
    }

    public function testNonCiscoVplsContextIsEnabled(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($device);
        $os->shouldReceive('discoverVrfs')->andReturnUsing(fn () => collect([
            new VrfModel(['vrf_oid' => '1', 'vrf_name' => 'blue', 'context_name' => 'vpls_blue']),
        ]));
        $os->shouldReceive('discoverVrfPorts')->andReturn(collect());
        $module = new VrfContextSettingTestVrf;

        $module->discover($os);

        $this->assertTrue($device->vrfs()->sole()->context_enabled);
        $this->assertSame(['vpls_blue'], $module->probed);
    }

    public function testRoutingCanEnableDisabledContext(): void
    {
        $device = Device::factory()->create();
        $vrf = VrfModel::factory()->for($device)->create(['context_name' => 'ctx-blue', 'context_enabled' => false, 'context_verified' => true]);
        $controller = Mockery::mock(EditRoutingController::class)->makePartial();
        $controller->shouldReceive('authorize')->once();

        $response = $controller->updateVrf(Request::create('/', 'PATCH', ['context_enabled' => true]), $device, $vrf);

        $this->assertSame('answering', $response->getData(true)['status']);
        $this->assertTrue($vrf->fresh()->context_enabled);
    }

    public function testSyncKeepsDisabledContextsAndRemovesMissingContexts(): void
    {
        $device = Device::factory()->create();
        VrfModel::factory()->for($device)->create([
            'context_name' => 'disabled', 'context_enabled' => false, 'context_verified' => true,
        ]);
        BgpPeer::factory()->for($device)->create(['context_name' => 'disabled']);
        BgpPeer::factory()->for($device)->create(['context_name' => 'missing']);
        $sync = new VrfContextSettingTestSync;

        $sync->sync($device);
        $this->assertSame(['disabled'], $device->bgppeers()->pluck('context_name')->all());
    }

    public function testManuallyAddedContextIsEnabled(): void
    {
        $device = Device::factory()->create(['os' => 'ios']);
        $controller = Mockery::mock(EditRoutingController::class)->makePartial();
        $controller->shouldReceive('authorize')->once();

        $response = $controller->storeVrf(Request::create('/', 'POST', ['context' => 'vpls_blue']), $device);

        $this->assertTrue($device->vrfs()->sole()->context_enabled);
        $this->assertSame('waiting', $response->getData(true)['vrfs'][0]['status']);
    }

    public function testManualContextKeepsItsPreferenceWhenDeviceListsTheVrf(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        VrfModel::factory()->for($device)->create([
            'vrf_oid' => VrfModel::contextOnlyOid('ctx-blue'),
            'vrf_name' => 'blue',
            'context_name' => 'ctx-blue',
            'context_manual' => true,
            'vrf_manual' => true,
            'context_enabled' => true,
        ]);
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($device);
        $os->shouldReceive('discoverVrfs')->andReturn(collect([
            new VrfModel(['vrf_oid' => '1', 'vrf_name' => 'blue', 'mplsVpnVrfDescription' => '']),
        ]));
        $os->shouldReceive('discoverVrfPorts')->andReturn(collect());
        $module = new VrfContextSettingTestVrf;

        $module->discover($os);

        $this->assertTrue($device->vrfs()->sole()->context_enabled);
        $this->assertSame(['ctx-blue'], $module->probed);
    }
}

class VrfContextSettingTestCisco extends Cisco
{
    public function __construct()
    {
    }

    public function mapContexts(Collection $vrfs): Collection
    {
        return $this->addVrfContexts($vrfs);
    }
}

class VrfContextSettingTestVrf extends Vrf
{
    /** @var list<string> */
    public array $probed = [];

    protected function checkContext(string $context): bool
    {
        $this->probed[] = $context;

        return true;
    }
}

class VrfContextSettingTestSync
{
    use SyncsModels;

    public function sync(Device $device): void
    {
        $this->syncVrfContextModels($device, 'bgppeers', collect());
    }
}
