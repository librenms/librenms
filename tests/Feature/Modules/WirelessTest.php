<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\WirelessSensor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\Wireless;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class WirelessTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string RADIO_DBM_OID = '.1.3.6.1.4.1.161.19.3.2.2.21.0';

    public function testPmpReceivePowerIsSeededFromTheLegacySignalSensor(): void
    {
        $arguments = $this->pollSensorArguments('pmp-rx');

        $this->assertContains('--source', $arguments);
        $this->assertStringEndsWith('sensor-signal-cambium-.1.3.6.1.4.1.161.19.3.2.2.21.0.rrd', $arguments[array_search('--source', $arguments) + 1]);
        $this->assertContains('DS:sensor=sensor[1]:GAUGE:600:U:U', $arguments);
    }

    public function testOtherSensorsHaveNoSource(): void
    {
        $arguments = $this->pollSensorArguments('pmp');

        $this->assertNotContains('--source', $arguments);
        $this->assertContains('DS:sensor:GAUGE:600:U:U', $arguments);
    }

    public function testDeviceThatDoesNotAnswerKeepsItsWirelessSensors(): void
    {
        $device = Device::factory()->create(['os' => 'openwrt']);
        $clients = WirelessSensor::factory()->for($device)->create([
            'sensor_class' => WirelessSensorType::Clients,
            'sensor_type' => 'openwrt',
            'sensor_index' => 'phy0-ap0',
            'sensor_current' => 3,
        ]);
        $frequency = WirelessSensor::factory()->for($device)->create([
            'sensor_class' => WirelessSensorType::Frequency,
            'sensor_type' => 'openwrt',
            'sensor_index' => 'phy0-ap0',
            'sensor_current' => 2412,
        ]);

        // only the overridden types run, the others would query the device
        $os = new class($device) extends OS\Openwrt
        {
            public function __construct(private readonly Device $dev)
            {
            }

            public function getDevice(): Device
            {
                return $this->dev;
            }

            public function discoverWirelessClients(): array
            {
                throw new SnmpConnectionException('Timeout: No Response from udp:192.0.2.1:161');
            }

            public function discoverWirelessFrequency(): array
            {
                return [];
            }
        };

        $module = new Wireless;
        $module->setSubmodules([WirelessSensorType::Clients->value, WirelessSensorType::Frequency->value]);
        $module->discover($os);

        // the type that failed is left alone, a type that answered with nothing is a real removal
        $this->assertDatabaseHas('wireless_sensors', ['sensor_id' => $clients->sensor_id]);
        $this->assertDatabaseMissing('wireless_sensors', ['sensor_id' => $frequency->sensor_id]);
    }

    /**
     * Poll one pmp power sensor and return the rrd create arguments the module wrote with
     *
     * @return string[]
     */
    private function pollSensorArguments(string $sensorType): array
    {
        $device = Device::factory()->create(['os' => 'pmp', 'hostname' => 'sm.example.com']);
        DeviceCache::setPrimary($device->device_id);
        WirelessSensor::factory()->for($device)->create([
            'sensor_class' => WirelessSensorType::Power,
            'sensor_type' => $sensorType,
            'sensor_index' => '0',
            'sensor_oids' => [self::RADIO_DBM_OID],
        ]);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        $os = OS::make($deviceArray);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('numeric')->andReturnSelf();
        $query->shouldReceive('get')->andReturn(new SnmpResponse([self::RADIO_DBM_OID => '-62']));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $arguments = [];
        $datastore = Mockery::mock(DataStorageInterface::class);
        $datastore->shouldReceive('put')->once()->withArgs(function ($device, string $measurement, array $tags) use (&$arguments): bool {
            $this->assertInstanceOf(RrdDefinition::class, $tags['rrd_def']);
            $arguments = $tags['rrd_def']->getArguments();

            return true;
        });

        (new Wireless)->poll($os, $datastore);

        return $arguments;
    }
}
