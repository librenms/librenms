<?php

namespace LibreNMS\Tests\Unit\Polling;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Enum\SensorType;
use LibreNMS\Polling\Method\Config\BmcConfig;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\DataSources\BmcDataSource;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Polling\Method\ProbeResult;
use LibreNMS\Polling\Secrets\Data\SnmpCommunitySecretData;
use LibreNMS\Tests\TestCase;
use Mockery;

final class BmcDataSourceTest extends TestCase
{
    /**
     * The walk data of the iDRAC cooling table and system status, as net-snmp reports them in tree format.
     */
    private const string COOLING_TABLE = <<<'EOT'
        IDRAC-MIB-SMIv2::coolingDeviceTable[1] = 1
        IDRAC-MIB-SMIv2::coolingDeviceReading[1] = 3600
        IDRAC-MIB-SMIv2::coolingDeviceLocationName[1] = "Fan 1"
        IDRAC-MIB-SMIv2::coolingDeviceUpperCriticalThreshold[1] = 10000
        IDRAC-MIB-SMIv2::coolingDeviceLowerCriticalThreshold[1] = 500
        IDRAC-MIB-SMIv2::coolingDeviceTable[2] = 2
        IDRAC-MIB-SMIv2::coolingDeviceReading[2] = 7200
        IDRAC-MIB-SMIv2::coolingDeviceLocationName[2] = "Fan 2"
        IDRAC-MIB-SMIv2::coolingDeviceUpperCriticalThreshold[2] = 10000
        IDRAC-MIB-SMIv2::coolingDeviceLowerCriticalThreshold[2] = 500
        EOT;

    public function testDiscoverSensorsFromTheBmcOsYaml(): void
    {
        $source = $this->source();
        $this->bindBmcBackend();

        $sensors = $source->discoverSensors(SensorType::cases());

        $this->assertCount(3, $sensors); // two fans and the system state

        $fans = $sensors->filter(fn ($sensor) => $sensor->sensor_class === 'fanspeed')->sortBy('sensor_index');
        $this->assertSame(['Fan 1', 'Fan 2'], $fans->pluck('sensor_descr')->all());
        $this->assertSame([3600, 7200], $fans->pluck('sensor_current')->all());
        $this->assertSame([10000, 10000], $fans->pluck('sensor_limit')->all());
        $this->assertSame([500, 500], $fans->pluck('sensor_limit_low')->all());
        $this->assertSame(['bmc', 'bmc'], $fans->pluck('poller_type')->all());
        $this->assertSame(['drac', 'drac'], $fans->pluck('sensor_type')->all());
        $this->assertSame(['.1.3.6.1.4.1.674.10892.5.4.700.12.1.6.1', '.1.3.6.1.4.1.674.10892.5.4.700.12.1.6.2'], $fans->pluck('sensor_oid')->all());

        $state = $sensors->first(fn ($sensor) => $sensor->sensor_class === 'state');
        $this->assertSame('Global System', $state->sensor_descr);
        $this->assertSame('drsGlobalSystemStatus', $state->sensor_type);
        $this->assertSame('.1.3.6.1.4.1.674.10892.5.2.1.0', $state->sensor_oid);
    }

    public function testDiscoverOnlyRequestedSensorTypes(): void
    {
        $source = $this->source();
        $this->bindBmcBackend();

        $sensors = $source->discoverSensors([SensorType::Fanspeed]);

        $this->assertCount(2, $sensors);
        $this->assertSame(['fanspeed', 'fanspeed'], $sensors->pluck('sensor_class')->all());
    }

    public function testNoSensorsWithoutYamlForTheBmcOs(): void
    {
        $source = $this->source('generic');
        $this->bindBmcBackend();

        $this->assertCount(0, $source->discoverSensors(SensorType::cases()));
    }

    public function testPollSensorsQueriesTheBmc(): void
    {
        $source = $this->source();
        $this->bindBmcBackend();
        $sensors = $source->discoverSensors(SensorType::cases());
        $sensors->each(function (Sensor $sensor): void {
            $sensor->sensor_id = match ($sensor->sensor_descr) {
                'Fan 1' => 1,
                'Fan 2' => 2,
                default => 3,
            };
        });
        $eloquent = new \Illuminate\Database\Eloquent\Collection($sensors->all());

        $this->assertSame([
            1 => '3600',
            2 => '7200',
            3 => '3',
        ], $source->pollSensors($eloquent));
    }

    private function source(string $bmcOs = 'drac'): BmcDataSource
    {
        $device = new Device(['hostname' => 'host.example.com']);
        $snmp = new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true]);
        $snmp->setRelation('secret', new Secret(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => 'shared']]));
        $device->setRelation('pollingMethods', new Collection([$snmp]));

        $base = SnmpConfig::make((new SnmpPollingMethod)->defaults(), new SnmpCommunitySecretData(community: 'shared'));

        return new BmcDataSource($device, new BmcConfig(
            hostname: 'idrac.example.com',
            version: $base->version,
            community: $base->community,
            authname: $base->authname,
            authpass: $base->authpass,
            authlevel: $base->authlevel,
            authalgo: $base->authalgo,
            cryptopass: $base->cryptopass,
            cryptoalgo: $base->cryptoalgo,
            transport: $base->transport,
            port: $base->port,
            context: $base->context,
            timeout: $base->timeout,
            retries: $base->retries,
            maxRepeaters: $base->maxRepeaters,
            maxOid: $base->maxOid,
            bulk: $base->bulk,
            portAssociationMode: $base->portAssociationMode,
        ), ProbeResult::success(['bmc_os' => $bmcOs]));
    }

    private function bindBmcBackend(): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')
            ->withArgs(fn (string $target, string $oid) => $target === 'idrac.example.com' && str_starts_with($oid, 'IDRAC-MIB-SMIv2::coolingDeviceTable'))
            ->andReturn(new RawSnmpResponse(self::COOLING_TABLE, '', 0));
        $backend->shouldReceive('walk')
            ->withArgs(fn (string $target, string $oid) => $target === 'idrac.example.com' && str_starts_with($oid, 'IDRAC-MIB-SMIv2::globalSystemStatus'))
            ->andReturn(new RawSnmpResponse('IDRAC-MIB-SMIv2::globalSystemStatus[0] = 3', '', 0));
        $backend->shouldReceive('walk')
            ->andReturn(new RawSnmpResponse('', '', 0));
        $values = [
            '.1.3.6.1.4.1.674.10892.5.4.700.12.1.6.1' => '3600',
            '.1.3.6.1.4.1.674.10892.5.4.700.12.1.6.2' => '7200',
            '.1.3.6.1.4.1.674.10892.5.2.1.0' => '3',
        ];
        $backend->shouldReceive('get')
            ->withArgs(fn (string $target, array $oids) => $target === 'idrac.example.com')
            ->andReturnUsing(function (string $target, array $oids) use ($values): RawSnmpResponse {
                $lines = array_map(fn ($oid) => sprintf('%s = %s', $oid, $values[$oid] ?? ''), $oids);

                return new RawSnmpResponse(implode("\n", $lines), '', 0);
            });

        $this->app->instance(SnmpBackendInterface::class, $backend);
    }
}
