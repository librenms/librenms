<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Http\Controllers\Device\EditRoutingController;
use App\Models\BgpPeer;
use App\Models\Device;
use App\Models\Vrf as VrfModel;
use Illuminate\Http\Request;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Modules\Vrf;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;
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
        $device = Device::factory()->create();
        $controller = Mockery::mock(EditRoutingController::class)->makePartial();
        $controller->shouldReceive('authorize')->once();

        $response = $controller->storeVrf(Request::create('/', 'POST', ['context' => 'ctx-blue']), $device);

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
