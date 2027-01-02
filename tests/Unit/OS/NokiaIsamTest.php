<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Sensor;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\OS\NokiaIsam;
use LibreNMS\Tests\InMemoryDbTestCase;

final class NokiaIsamTest extends InMemoryDbTestCase
{
    public function testTransceiversOfAShelfWithoutSlotNamesHaveNoPort(): void
    {
        $os = $this->isam([
            'ASAM-SYSTEM-MIB::asamPortNumberingMethodSystem.0' => '2',
            'ASAM-EQUIP-MIB::eqptHolderActualType.17' => 'NFXS-D',
            'SFP-MIB::sfpInvAvailable.4353.257' => 'noError',
            'SFP-MIB::sfpInvMfgName.4353.257' => 'FLEXOPTIX',
        ]);

        $transceivers = $os->discoverTransceivers();

        $this->assertSame([['4353.257', 'FLEXOPTIX', 0]], $transceivers->map->only(['index', 'vendor', 'port_id'])->map(array_values(...))->all());
    }

    public function testSfpPowerUsesTheThresholdsOfTheRssiProfile(): void
    {
        $os = $this->isam([
            'SFP-MIB::sfpDiagRxPower.4353.257' => '-14.91 dBm',
            'SFP-MIB::sfpDiagRSSIRxPowerAlmLow.4353.257' => '-28.00 dBm',
            'SFP-MIB::sfpDiagRSSIRxPowerWarnLow.4353.257' => '-26.50 dBm',
            'SFP-MIB::sfpDiagRSSIRxPowerWarnHigh.4353.257' => '-8 dBm',
            'SFP-MIB::sfpDiagRSSIRxPowerAlmHigh.4353.257' => 'not-available',
        ]);

        (new Sensors)->discover($os);

        $sensor = Sensor::where('device_id', $os->getDeviceId())->sole();
        $this->assertSame(
            [-14.91, -28.0, -26.5, -8.0, null],
            [$sensor->sensor_current, $sensor->sensor_limit_low, $sensor->sensor_limit_low_warn, $sensor->sensor_limit_warn, $sensor->sensor_limit],
        );
    }

    /**
     * @param  array<string, string>  $values
     */
    private function isam(array $values): NokiaIsam
    {
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->allows('get')->andReturnUsing(fn (string $target, array $oids): SnmpResponse => new SnmpResponse(array_intersect_key($values, array_flip($oids))));
        $backend->allows('walk')->andReturnUsing(fn (string $target, string $oid): SnmpResponse => new SnmpResponse(
            array_filter($values, fn (string $key): bool => str_starts_with($key, "$oid."), ARRAY_FILTER_USE_KEY),
        ));

        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DevicePollingMethod::factory()->create(['device_id' => $device->device_id, 'method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        $os = OS::make($deviceArray);
        $this->assertInstanceOf(NokiaIsam::class, $os);

        return $os;
    }
}
