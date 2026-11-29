<?php

/**
 * SensorsTest.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Sensor;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\SensorsDiscovery;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Methods\RedfishPollingMethod;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Polling\Method\Methods\UnixAgentPollingMethod;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;

final class SensorsTest extends InMemoryDbTestCase
{
    use FakesPollingMethods;

    private const string SENSOR_OUTPUT = <<<'EOT'
FAN1             | 3600.000   | RPM        | ok    | 300.000   | 500.000   | 700.000   | 25300.000 | 25400.000 | 25500.000
CPU Temp         | 45.000     | degrees C  | ok    | na        | na        | na        | 85.000    | 90.000    | 95.000
Chassis Intru    | 0x0        | discrete   | 0x0080| na        | na        | na        | na        | na        | na
12V              | na         | Volts      | na    | na        | na        | na        | na        | na        | na
VCORE            | 1.310      | Volts      | ok    | na        | 0.680     | 0.700     | 1.450     | 1.520     | na
EOT;

    private const string SDR_OUTPUT = <<<'EOT'
 CPU Temp,47,degrees C,ok,
 FAN1,E1h,RPM,ok,
 PS Status,0x01,discrete,ok,
 EOT;

    /**
     * The sensor readings the Redfish check crawled, in the layout of the Redfish data source.
     *
     * @var list<array{name: string, class: string, value: float|null, warn_low: float|null, warn_high: float|null, crit_low: float|null, crit_high: float|null, chassis: string, source: string}>
     */
    private const array REDFISH_READINGS = [
        [
            'name' => 'CPU Temp',
            'class' => 'temperature',
            'value' => 47.0,
            'warn_low' => null,
            'warn_high' => 80.0,
            'crit_low' => null,
            'crit_high' => 95.0,
            'chassis' => '1',
            'source' => '/Chassis/1/Thermal/CPU Temp',
        ],
        [
            'name' => 'Inlet Temp',
            'class' => 'temperature',
            'value' => 25.5,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Thermal/Inlet Temp',
        ],
        [
            'name' => 'Fan 1',
            'class' => 'fanspeed',
            'value' => 3600.0,
            'warn_low' => 960.0,
            'warn_high' => null,
            'crit_low' => 600.0,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Thermal/Fan 1',
        ],
        [
            'name' => 'PS1 Voltage',
            'class' => 'voltage',
            'value' => 12.1,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Thermal/PS1 Voltage',
        ],
        [
            'name' => 'Power Supply 1',
            'class' => 'power',
            'value' => 120.5,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Power/Power Supply 1',
        ],
        [
            'name' => 'Power Supply 1 Health',
            'class' => 'state',
            'value' => 0.0,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Power/Power Supply 1 Health',
        ],
        [
            'name' => 'Power Supply 1 State',
            'class' => 'state',
            'value' => 1.0,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Power/Power Supply 1 State',
        ],
        [
            'name' => 'Power Consumption',
            'class' => 'power_consumed',
            'value' => 540.2,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/Power/Power Consumption',
        ],
        [
            'name' => 'System Chassis Health',
            'class' => 'state',
            'value' => 0.0,
            'warn_low' => null,
            'warn_high' => null,
            'crit_low' => null,
            'crit_high' => null,
            'chassis' => '1',
            'source' => '/Chassis/1/System Chassis Health',
        ],
    ];

    private Device $device;
    private DevicePollingMethod $ipmiMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'linux']);
        $this->ipmiMethod = DevicePollingMethod::factory()->create([
            'device_id' => $this->device->device_id,
            'method_type' => PollingMethodType::Ipmi,
            'affects_availability' => false,
            'last_check_successful' => true,
            'settings' => ['hostname' => 'bmc.example.com', 'type' => 'lanplus'],
        ]);
        DeviceCache::setPrimary($this->device->device_id);

        Process::fake(fn (PendingProcess $process) => in_array('sdr', (array) $process->command)
            ? self::SDR_OUTPUT
            : self::SENSOR_OUTPUT);
    }

    public function testIpmiDiscoverAndPoll(): void
    {
        $module = new Sensors;
        $module->discover($this->os());

        Process::assertRan(fn (PendingProcess $process) => ($process->environment['LC_ALL'] ?? null) === 'C');

        $sensors = $this->device->sensors()->orderBy('sensor_index')->get();
        $this->assertSame(['CPU Temp', 'FAN1', 'VCORE'], $sensors->pluck('sensor_descr')->all());
        $this->assertSame(['temperature', 'fanspeed', 'voltage'], $sensors->pluck('sensor_class')->all());
        // discrete sensors consume an index so existing sensors keep their index
        $this->assertEquals([0, 2, 3], $sensors->pluck('sensor_index')->all());
        $this->assertEquals(45, $sensors[0]->sensor_current);
        $this->assertEquals(90, $sensors[0]->sensor_limit);
        $this->assertEquals(500, $sensors[1]->sensor_limit_low);
        $this->assertEquals(1.52, $sensors[2]->sensor_limit);
        $this->assertEquals(1.45, $sensors[2]->sensor_limit_warn);
        $this->assertEquals(0.68, $sensors[2]->sensor_limit_low);
        $this->assertEquals(0.7, $sensors[2]->sensor_limit_low_warn);
        $this->assertTrue($module->dataExists($this->device));

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $this->device->hostname, 'class' => 'temperature', 'type' => 'ipmi', 'descr' => 'CPU Temp'] && $fields == ['sensor' => 47]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $this->device->hostname, 'class' => 'fanspeed', 'type' => 'ipmi', 'descr' => 'FAN1'] && $fields == ['sensor' => 225]);

        $module->poll($this->os(), $datastore);

        $this->assertEquals([47, 225, 1.31], $this->device->sensors()->orderBy('sensor_index')->pluck('sensor_current')->all());
    }

    public function testRedfishDiscoverAndPoll(): void
    {
        $os = $this->makeOs([PollingMethodType::Redfish]);
        $this->fakeMethod(RedfishPollingMethod::class, true, ['readings' => self::REDFISH_READINGS]);

        $module = new Sensors;
        $module->discover($os);

        $sensors = $os->getDevice()->sensors()->orderBy('sensor_index')->get();
        $this->assertSame(
            ['CPU Temp', 'Inlet Temp', 'Fan 1', 'PS1 Voltage', 'Power Supply 1', 'Power Supply 1 Health', 'Power Supply 1 State', 'Power Consumption', 'System Chassis Health'],
            $sensors->pluck('sensor_descr')->all()
        );
        $this->assertSame(['redfish', 'redfish', 'redfish', 'redfish', 'redfish', 'redfish', 'redfish', 'redfish', 'redfish'], $sensors->pluck('poller_type')->all());
        $this->assertSame(
            ['temperature', 'temperature', 'fanspeed', 'voltage', 'power', 'state', 'state', 'power_consumed', 'state'],
            $sensors->pluck('sensor_class')->all()
        );
        $this->assertEquals([0, 1, 2, 3, 4, 5, 6, 7, 8], $sensors->pluck('sensor_index')->all());
        $this->assertEquals(47, $sensors[0]->sensor_current);
        $this->assertEquals(25.5, $sensors[1]->sensor_current);
        $this->assertEquals(3600, $sensors[2]->sensor_current);
        $this->assertEquals(12.1, $sensors[3]->sensor_current);
        $this->assertEquals(0.0, $sensors[5]->sensor_current);
        $this->assertEquals(1.0, $sensors[6]->sensor_current);
        $this->assertEquals(95, $sensors[0]->sensor_limit);
        $this->assertEquals(80, $sensors[0]->sensor_limit_warn);
        $this->assertEquals(960, $sensors[2]->sensor_limit_low_warn);
        $this->assertEquals(600, $sensors[2]->sensor_limit_low);
        $this->assertTrue($module->dataExists($os->getDevice()));

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'temperature', 'type' => 'redfish', 'descr' => 'CPU Temp'] && $fields == ['sensor' => 47]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'temperature', 'type' => 'redfish', 'descr' => 'Inlet Temp'] && $fields == ['sensor' => 25.5]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'fanspeed', 'type' => 'redfish', 'descr' => 'Fan 1'] && $fields == ['sensor' => 3600]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'voltage', 'type' => 'redfish', 'descr' => 'PS1 Voltage'] && $fields == ['sensor' => 12.1]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'power', 'type' => 'redfish', 'descr' => 'Power Supply 1'] && $fields == ['sensor' => 120.5]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'state', 'type' => 'redfish', 'descr' => 'Power Supply 1 Health'] && $fields == ['sensor' => 0.0]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'state', 'type' => 'redfish', 'descr' => 'Power Supply 1 State'] && $fields == ['sensor' => 1.0]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'power_consumed', 'type' => 'redfish', 'descr' => 'Power Consumption'] && $fields == ['sensor' => 540.2]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement == 'sensor'
            && $tags == ['hostname' => $os->getDevice()->hostname, 'class' => 'state', 'type' => 'redfish', 'descr' => 'System Chassis Health'] && $fields == ['sensor' => 0.0]);

        $this->assertTrue($module->shouldPoll($os));
        $module->poll($os, $datastore);

        $this->assertEquals(
            [47, 25.5, 3600, 12.1, 120.5, 0.0, 1.0, 540.2, 0.0],
            $os->getDevice()->sensors()->orderBy('sensor_index')->pluck('sensor_current')->all()
        );
    }

    public function testIpmiPortAndTimeoutAreLeftToIpmitoolUnlessSet(): void
    {
        (new Sensors)->discover($this->os());

        Process::assertRan(fn (PendingProcess $process) => ! in_array('-p', (array) $process->command) && ! in_array('-N', (array) $process->command));

        $this->ipmiMethod->update(['settings' => ['hostname' => 'bmc.example.com', 'type' => 'lanplus', 'port' => 6230, 'timeout' => 5]]);
        (new Sensors)->discover($this->os());

        Process::assertRan(function (PendingProcess $process): bool {
            $command = implode(' ', (array) $process->command);

            return str_contains($command, '-p 6230') && str_contains($command, '-N 5');
        });
    }

    public function testRediscoveryDoesNotUpdateUnchangedSensors(): void
    {
        $module = new Sensors;
        $module->discover($this->os());
        $sensor_ids = $this->device->sensors()->orderBy('sensor_index')->pluck('sensor_id')->all();

        $updated = [];
        Event::listen('eloquent.updated: ' . Sensor::class, function (Sensor $sensor) use (&$updated): void {
            $updated[] = $sensor->sensor_descr;
        });

        $module->discover($this->os());

        $this->assertSame([], $updated);
        $this->assertSame($sensor_ids, $this->device->sensors()->orderBy('sensor_index')->pluck('sensor_id')->all());
    }

    public function testIpmitoolRunsOnceForAllClasses(): void
    {
        (new Sensors)->discover($this->os());

        Process::assertRanTimes(fn (PendingProcess $process) => in_array('sensor', (array) $process->command), 1);
    }

    public function testSubmodulesReplaceOnlyTheirClass(): void
    {
        (new Sensors)->discover($this->os());

        // the fan and voltage are gone, only temperature is discovered
        Process::fake(fn () => "CPU Temp | 50.000 | degrees C | ok\n");
        $module = new Sensors;
        $module->setSubmodules(['temperature']);
        $module->discover($this->os());

        $sensors = $this->device->sensors()->orderBy('sensor_index')->get();
        $this->assertSame(['temperature', 'fanspeed', 'voltage'], $sensors->pluck('sensor_class')->all());
        $this->assertEquals(50, $sensors[0]->sensor_current);
    }

    public function testSubmoduleRemovesSensorsTheToolNoLongerReports(): void
    {
        (new Sensors)->discover($this->os());

        // ipmitool answers with a fan only, the temperature is gone
        Process::fake(fn () => "FAN1 | 3600.000 | RPM | ok\n");
        $module = new Sensors;
        $module->setSubmodules(['temperature']);
        $module->discover($this->os());

        $this->assertSame(['fanspeed', 'voltage'], $this->device->sensors()->orderBy('sensor_index')->pluck('sensor_class')->all());
    }

    public function testSensorsOfOtherClassesAreDropped(): void
    {
        // the source returns a voltage sensor when only temperature is discovered
        $source = new class implements SensorsDiscovery
        {
            public function discoverSensors(array $types): Collection
            {
                return new Collection([new Sensor([
                    'sensor_class' => 'voltage',
                    'sensor_oid' => '.1.3.6.1.4.1.2021.13.16.4.1.3.1',
                    'sensor_index' => '1',
                    'sensor_type' => 'test',
                    'sensor_descr' => 'Voltage',
                    'sensor_current' => 12,
                ])]);
            }
        };
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($this->device);
        $os->shouldReceive('dataSource')->andReturnUsing(fn (PollingMethodType $method) => $method === PollingMethodType::Snmp ? $source : null);

        $module = new Sensors;
        $module->setSubmodules(['temperature']);
        $module->discover($os);

        $this->assertSame(0, $this->device->sensors()->count());
    }

    public function testRedfishRediscoveryDoesNotUpdateUnchangedSensors(): void
    {
        $module = new Sensors;
        $os = $this->makeOs([PollingMethodType::Redfish]);
        $this->fakeMethod(RedfishPollingMethod::class, true, ['readings' => self::REDFISH_READINGS]);
        $module->discover($os);
        $sensor_ids = $os->getDevice()->sensors()->orderBy('sensor_index')->pluck('sensor_id')->all();

        $updated = [];
        Event::listen('eloquent.updated: ' . Sensor::class, function (Sensor $sensor) use (&$updated): void {
            $updated[] = $sensor->sensor_descr;
        });

        // a fresh run with the same readings
        $os = $this->freshOs($os);
        $module->discover($os);

        $this->assertSame([], $updated);
        $this->assertSame($sensor_ids, $os->getDevice()->sensors()->orderBy('sensor_index')->pluck('sensor_id')->all());
    }

    public function testIpmiDiscoverHandlesEmptyAndShortOutput(): void
    {
        Process::fake(fn () => "\nCPU Temp | 45.000 | degrees C | ok\n\n");

        (new Sensors)->discover($this->os());

        $sensor = $this->device->sensors()->sole();
        $this->assertSame('CPU Temp', $sensor->sensor_descr);
        $this->assertEquals(45, $sensor->sensor_current);
        $this->assertNull($sensor->sensor_limit_warn);

        // ipmitool reports nothing when the BMC is not responding, the sensors are kept
        Process::fake(fn () => '');
        (new Sensors)->discover($this->os());

        $this->assertSame(1, $this->device->sensors()->count());
    }

    public function testIpmiSensorsNeedTheIpmiMethod(): void
    {
        $module = new Sensors;

        $this->assertTrue($module->shouldDiscover($this->os()));
        $this->assertFalse($module->shouldPoll($this->os())); // no sensors discovered

        $module->discover($this->os());
        $this->assertTrue($module->shouldPoll($this->os()));

        // a failure in an earlier poll is checked again
        $this->ipmiMethod->update(['last_check_successful' => false]);
        $this->assertTrue($module->shouldPoll($this->os()));

        // the IPMI check fails
        Process::fake(fn () => Process::result(exitCode: 1));
        $this->assertFalse($module->shouldPoll($this->os()));

        // no IPMI polling method
        $this->ipmiMethod->delete();
        $os = $this->os();

        $this->assertFalse($module->shouldDiscover($os));
        $this->assertFalse($module->shouldPoll($os));
    }

    public function testRedfishSensorsNeedTheRedfishMethod(): void
    {
        $module = new Sensors;
        $os = $this->makeOs([PollingMethodType::Redfish]);
        $this->fakeMethod(RedfishPollingMethod::class, true, ['readings' => self::REDFISH_READINGS]);

        $this->assertTrue($module->shouldDiscover($os));
        $this->assertFalse($module->shouldPoll($os)); // no sensors discovered

        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));

        // a failure in an earlier poll is checked again
        $os->getDevice()->pollingMethod(PollingMethodType::Redfish)?->update(['last_check_successful' => false]);
        $this->assertTrue($module->shouldPoll($this->freshOs($os)));

        // the Redfish check fails
        $this->fakeMethod(RedfishPollingMethod::class, false);
        $this->assertFalse($module->shouldPoll($this->freshOs($os)));

        // no Redfish polling method
        $os = $this->makeOs([]);
        $this->assertFalse($module->shouldDiscover($os));
        $this->assertFalse($module->shouldPoll($os));
    }

    public function testPollUsesTheSdrFromTheIpmiCheck(): void
    {
        $module = new Sensors;
        Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'ipmi', 'sensor_class' => 'temperature', 'sensor_index' => '0', 'sensor_type' => 'ipmi', 'sensor_descr' => 'CPU Temp']);

        $os = $this->os();
        $this->assertTrue($module->shouldPoll($os));
        $module->poll($os, Mockery::mock(WriteInterface::class)->shouldIgnoreMissing());

        // the check reads the records, polling does not run ipmitool again
        Process::assertRanTimes(fn (PendingProcess $process) => in_array('sdr', (array) $process->command), 1);
        Process::assertDidntRun(fn (PendingProcess $process) => in_array('power', (array) $process->command));
        $this->assertEquals(47, $this->device->sensors()->where('sensor_descr', 'CPU Temp')->value('sensor_current'));
    }

    public function testSensorsWithoutAReadingAreNotRecorded(): void
    {
        $os = $this->makeOs([PollingMethodType::Redfish]);
        $this->fakeMethod(RedfishPollingMethod::class, true, ['readings' => self::REDFISH_READINGS]);

        $module = new Sensors;
        $module->discover($os);

        // the crawl no longer reaches the fan
        $readings = array_map(fn (array $reading) => $reading['name'] === 'Fan 1' ? [...$reading, 'value' => null] : $reading, self::REDFISH_READINGS);
        $os = $this->freshOs($os);
        $this->fakeMethod(RedfishPollingMethod::class, true, ['readings' => $readings]);

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->times(8)->withArgs(fn ($measurement, $fields, $tags) => $tags['type'] == 'redfish' && $tags['descr'] != 'Fan 1');

        $module->poll($os, $datastore);

        $fan = Sensor::where('device_id', $os->getDeviceId())->where('sensor_descr', 'Fan 1')->first();
        $this->assertEquals(3600, $fan->sensor_current); // the last polled value is kept
    }

    public function testAgentHddtempDiscoverAndPoll(): void
    {
        $os = $this->makeOs([PollingMethodType::UnixAgent]);
        $this->fakeMethod(UnixAgentPollingMethod::class, true, ['output' => "<<<hddtemp>>>\n|/dev/sda|WDC WD1003FBYX|35|C||/dev/sdb|ST4000|SLP|*|\n"]);
        $module = new Sensors;

        $module->discover($os);

        $sensors = Sensor::where('device_id', $os->getDeviceId())->orderBy('sensor_index')->get();
        $this->assertSame(['agent', 'agent'], $sensors->pluck('poller_type')->all());
        $this->assertSame(['/dev/sda: WDC WD1003FBYX', '/dev/sdb: ST4000'], $sensors->pluck('sensor_descr')->all());
        $this->assertEquals([35, null], $sensors->pluck('sensor_current')->all());

        // a sleeping disk is not polled
        $this->fakeMethod(UnixAgentPollingMethod::class, true, ['output' => "<<<hddtemp>>>\n|/dev/sda|WDC WD1003FBYX|37|C||/dev/sdb|ST4000|SLP|*|\n"]);
        $device = DeviceCache::refresh($os->getDeviceId())->toArray();
        $os = OS::make($device);
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $tags['index'] == 1 && $fields == ['sensor' => 37]);

        $this->assertTrue($module->shouldPoll($os));
        $module->poll($os, $datastore);

        $this->assertEquals([37, null], Sensor::where('device_id', $os->getDeviceId())->orderBy('sensor_index')->pluck('sensor_current')->all());
    }

    public function testEachMethodSyncsOnlyItsSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::UnixAgent]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'linux']);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'ipmi', 'sensor_class' => 'temperature', 'sensor_index' => '0', 'sensor_type' => 'ipmi']);
        $this->fakeMethod(UnixAgentPollingMethod::class, true, ['output' => "<<<hddtemp>>>\n|/dev/sda|WDC WD1003FBYX|35|C|\n"]);

        (new Sensors)->discover($os);

        // the device has no SNMP or IPMI method, their sensors are kept
        $this->assertSame(['agent', 'ipmi', 'snmp'], Sensor::where('device_id', $os->getDeviceId())->orderBy('poller_type')->pluck('poller_type')->all());
    }

    public function testRedfishEachMethodSyncsOnlyItsSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::Redfish]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'linux']);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'ipmi', 'sensor_class' => 'temperature', 'sensor_index' => '0', 'sensor_type' => 'ipmi']);
        $this->fakeMethod(RedfishPollingMethod::class, true, ['readings' => self::REDFISH_READINGS]);

        (new Sensors)->discover($os);

        // the device has no SNMP or IPMI method, their sensors are kept
        $this->assertSame(['ipmi', 'redfish', 'snmp'], Sensor::where('device_id', $os->getDeviceId())->orderBy('poller_type')->pluck('poller_type')->unique()->values()->all());
    }

    public function testUnavailableMethodKeepsItsSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::UnixAgent]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'agent', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'hddtemp']);
        $this->fakeMethod(UnixAgentPollingMethod::class, false);

        $module = new Sensors;
        $this->assertFalse($module->shouldDiscover($os));
        $module->discover($os);

        $this->assertSame(1, Sensor::where('device_id', $os->getDeviceId())->count());
    }

    public function testRedfishUnavailableMethodKeepsItsSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::Redfish]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'redfish', 'sensor_class' => 'temperature', 'sensor_index' => '0', 'sensor_type' => 'redfish']);
        $this->fakeMethod(RedfishPollingMethod::class, false);

        $module = new Sensors;
        $this->assertFalse($module->shouldDiscover($os));
        $module->discover($os);

        $this->assertSame(1, Sensor::where('device_id', $os->getDeviceId())->count());
    }

    public function testAgentWithoutHddtempKeepsItsSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::UnixAgent]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'agent', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'hddtemp']);

        foreach (["<<<hddtemp>>>\n\n", "<<<df>>>\n/dev/sda1 100 50 50 50% /\n"] as $output) {
            $this->fakeMethod(UnixAgentPollingMethod::class, true, ['output' => $output]);
            (new Sensors)->discover($os);

            $this->assertSame(1, Sensor::where('device_id', $os->getDeviceId())->count());
        }
    }

    public function testSnmpSensorsAreKeptWhenTheDeviceDoesNotAnswerDiscovery(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature']);
        $this->fakeSnmpTimeout(fn (): bool => false);

        (new Sensors)->discover($os);

        $this->assertSame(1, Sensor::where('device_id', $os->getDeviceId())->count());
    }

    public function testSnmpSensorsAreNotRecordedWhenTheDeviceDoesNotAnswer(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $oid = '.1.3.6.1.4.1.2021.13.16.2.1.3.1';
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_oid' => $oid, 'sensor_current' => 37]);
        $this->fakeSnmpTimeout(fn (array $oids): bool => in_array($oid, $oids));

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');
        (new Sensors)->poll($os, $datastore);

        $this->assertEquals(37, Sensor::where('device_id', $os->getDeviceId())->value('sensor_current'));
    }

    public function testLegacyPollingIncludeAdjustsTheValues(): void
    {
        $dir = base_path('includes/polling/sensors/temperature');
        $file = "$dir/linux.inc.php";
        if (file_exists($file)) {
            $this->markTestSkipped("$file exists");
        }

        $os = $this->makeOs([PollingMethodType::Snmp]);
        $oid = '.1.3.6.1.4.1.2021.13.16.2.1.3.1';
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_oid' => $oid, 'sensor_divisor' => 10, 'sensor_current' => 0]);
        $this->fakeSnmp(fn (array $oids): ?RawSnmpResponse => in_array($oid, $oids) ? new RawSnmpResponse("$oid = 37", '', 0) : null);

        // remove only the directories the test creates
        $root = base_path('includes/polling/sensors');
        $created = is_dir($root) ? (is_dir($dir) ? null : $dir) : $root;
        File::ensureDirectoryExists($dir);
        file_put_contents($file, '<?php if ($class == "temperature" && $device["os"] == "linux") { $sensor_value = $snmp_data[$sensor["sensor_oid"]] * 2; }');

        try {
            $datastore = Mockery::mock(WriteInterface::class);
            $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields) => $fields == ['sensor' => 7.4]);
            (new Sensors)->poll($os, $datastore);
        } finally {
            unlink($file);
            if ($created !== null) {
                File::deleteDirectory($created);
            }
        }

        // the include runs before the divisor
        $this->assertEquals(7.4, Sensor::where('device_id', $os->getDeviceId())->value('sensor_current'));
    }

    public function testRemovingAMethodDeletesOnlyItsSensors(): void
    {
        Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'linux']);
        Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'agent', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'hddtemp']);

        (new Sensors)->removeMethodData($this->device, PollingMethodType::UnixAgent);

        $this->assertSame(['snmp'], $this->device->sensors()->pluck('poller_type')->all());
    }

    public function testRedfishRemovingAMethodDeletesOnlyItsSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::Redfish]);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_index' => '1', 'sensor_type' => 'linux']);
        Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'redfish', 'sensor_class' => 'temperature', 'sensor_index' => '0', 'sensor_type' => 'redfish']);

        (new Sensors)->removeMethodData($os->getDevice(), PollingMethodType::Redfish);

        $this->assertSame(['snmp'], $os->getDevice()->sensors()->pluck('poller_type')->all());
    }

    /**
     * The device answers the SNMP check, then times out on walks and on the gets the callback selects
     *
     * @param  callable(string[]): bool  $getTimesOut
     */
    private function fakeSnmpTimeout(callable $getTimesOut): void
    {
        $timeout = new RawSnmpResponse('', 'Timeout: No Response from 192.0.2.1', 1);
        $this->fakeSnmp(fn (array $oids): ?RawSnmpResponse => $getTimesOut($oids) ? $timeout : null, $timeout);
    }

    /**
     * The device answers the SNMP check and the gets with the response of the callback
     *
     * @param  callable(string[]): ?RawSnmpResponse  $get  null to answer as the SNMP check
     */
    private function fakeSnmp(callable $get, ?RawSnmpResponse $walk = null): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->andReturnUsing(fn (string $target, array $oids): RawSnmpResponse => $get($oids)
            ?? new RawSnmpResponse('SNMPv2-MIB::sysObjectID.0 = .1.3.6.1.1.1.1', '', 0));
        $backend->shouldReceive('walk')->andReturn($walk ?? new RawSnmpResponse('', '', 0));
        $this->app->instance(SnmpBackendInterface::class, $backend);
        $this->app->instance(SnmpPollingMethod::class, new SnmpPollingMethod($backend));
    }

    private function os(): OS
    {
        // simulate a fresh discovery/poller run
        $device = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($device);
    }

    /**
     * A fresh OS for the same device, like a new discovery/poller invocation
     */
    private function freshOs(OS $os): OS
    {
        $device = DeviceCache::refresh($os->getDeviceId())->toArray();

        return OS::make($device);
    }
}
