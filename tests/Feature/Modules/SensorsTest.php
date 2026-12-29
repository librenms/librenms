<?php

declare(strict_types=1);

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

use App\Discovery\CustomSensors;
use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Customoid;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Sensor;
use App\Models\SensorToStateIndex;
use App\Models\StateIndex;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InfluxDB\Database;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Store\Datastore;
use LibreNMS\Data\Store\InfluxDB;
use LibreNMS\Data\Store\Rrd;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SensorType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\Datastore as DatastoreContract;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\SensorsDiscovery;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Polling\Method\Methods\UnixAgentPollingMethod;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\RRD\RrdPath;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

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

        Process::fake(fn (PendingProcess $process): string => in_array('sdr', (array) $process->command)
            ? self::SDR_OUTPUT
            : self::SENSOR_OUTPUT);
    }

    public function testIpmiDiscoverAndPoll(): void
    {
        $module = new Sensors;
        $module->discover($this->os());

        Process::assertRan(fn (PendingProcess $process): bool => ($process->environment['LC_ALL'] ?? null) === 'C');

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
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags): bool => $measurement == 'sensor'
            && $tags == ['hostname' => $this->device->hostname, 'class' => 'temperature', 'type' => 'ipmi', 'descr' => 'CPU Temp'] && $fields == ['sensor' => 47]);
        $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags): bool => $measurement == 'sensor'
            && $tags == ['hostname' => $this->device->hostname, 'class' => 'fanspeed', 'type' => 'ipmi', 'descr' => 'FAN1'] && $fields == ['sensor' => 225]);

        $module->poll($this->os(), $datastore);

        $this->assertEquals([47, 225, 1.31], $this->device->sensors()->orderBy('sensor_index')->pluck('sensor_current')->all());
    }

    public function testIpmiPortAndTimeoutAreLeftToIpmitoolUnlessSet(): void
    {
        (new Sensors)->discover($this->os());

        Process::assertRan(fn (PendingProcess $process): bool => ! in_array('-p', (array) $process->command) && ! in_array('-N', (array) $process->command));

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

        Process::assertRanTimes(fn (PendingProcess $process): bool => in_array('sensor', (array) $process->command), 1);
    }

    public function testSubmodulesReplaceOnlyTheirClass(): void
    {
        (new Sensors)->discover($this->os());

        // the fan and voltage are gone, only temperature is discovered
        Process::fake(fn (): string => "CPU Temp | 50.000 | degrees C | ok\n");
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
        Process::fake(fn (): string => "FAN1 | 3600.000 | RPM | ok\n");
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
        $os->shouldReceive('dataSource')->andReturnUsing(fn (PollingMethodType $method): ?object => $method === PollingMethodType::Snmp ? $source : null);

        $module = new Sensors;
        $module->setSubmodules(['temperature']);
        $module->discover($os);

        $this->assertSame(0, $this->device->sensors()->count());
    }

    public function testAFailingSourceKeepsOnlyItsSensors(): void
    {
        $existing = fn (string $class, string $index, ?string $source) => Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'snmp', 'sensor_class' => $class, 'sensor_type' => 'test', 'sensor_index' => $index, 'sensor_source' => $source]);
        $existing('temperature', 'broken', 'broken');
        $existing('temperature', 'working', 'working');
        $existing('temperature', 'untagged', null);
        $existing('temperature', 'converted', 'legacy');
        $existing('voltage', 'untagged', null);
        $state = $existing('state', 'broken', 'broken');
        $stateIndex = StateIndex::create(['state_name' => 'test']);
        $stateIndex->translations()->create(['state_descr' => 'ok', 'state_draw_graph' => 0, 'state_value' => 1, 'state_generic_value' => 0]);
        SensorToStateIndex::create(['sensor_id' => $state->sensor_id, 'state_index_id' => $stateIndex->state_index_id]);
        $errors = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$errors): void {
            if ($log->level == 'error') {
                $errors[] = $log->message;
            }
        });

        $module = new Sensors;
        $module->discover($this->sourcesOs());

        // the untagged voltage is not of a class of the failed source
        $this->assertSame(['state-broken', 'temperature-broken', 'temperature-converted', 'temperature-new', 'temperature-untagged'], $this->device->sensors()->orderBy('sensor_class')->orderBy('sensor_index')->get()
            ->map(fn (Sensor $sensor): string => "$sensor->sensor_class-$sensor->sensor_index")->all());
        $this->assertSame('working', $this->device->sensors()->where('sensor_index', 'new')->value('sensor_source'));
        $this->assertSame(1, SensorToStateIndex::where('sensor_id', $state->sensor_id)->count());
        $this->assertSame(['Sensor source broken failed, keeping its sensors: RuntimeException broken'], $errors);
    }

    public function testASourceTheDeviceDoesNotAnswerKeepsOnlyItsSensors(): void
    {
        Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_type' => 'test', 'sensor_index' => 'broken', 'sensor_source' => 'broken']);
        Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_type' => 'test', 'sensor_index' => 'working', 'sensor_source' => 'working']);

        (new Sensors)->discover($this->sourcesOs(new SnmpConnectionException('Timeout: No Response from 192.0.2.1')));

        $this->assertSame(['broken', 'new'], $this->device->sensors()->orderBy('sensor_index')->pluck('sensor_index')->all());
    }

    public function testIpmiThatDoesNotAnswerKeepsItsSensorsAndOtherMethodsAreDiscovered(): void
    {
        (new Sensors)->discover($this->os());
        DevicePollingMethod::factory()->create(['device_id' => $this->device->device_id, 'method_type' => PollingMethodType::UnixAgent, 'affects_availability' => false]);
        $this->fakeMethod(UnixAgentPollingMethod::class, true, ['output' => "<<<hddtemp>>>\n|/dev/sda|WDC WD1003FBYX|35|C|\n"]);
        // the check answers, the sensor command does not
        Process::fake(fn (PendingProcess $process) => in_array('sensor', (array) $process->command)
            ? Process::result('', 'Error: Unable to establish IPMI v2 / RMCP+ session', 1)
            : self::SDR_OUTPUT);

        (new Sensors)->discover($this->os());

        $this->assertSame(['agent', 'ipmi', 'ipmi', 'ipmi'], $this->device->sensors()->orderBy('poller_type')->pluck('poller_type')->all());
    }

    public function testIpmiDiscoverHandlesEmptyAndShortOutput(): void
    {
        Process::fake(fn (): string => "\nCPU Temp | 45.000 | degrees C | ok\n\n");

        (new Sensors)->discover($this->os());

        $sensor = $this->device->sensors()->sole();
        $this->assertSame('CPU Temp', $sensor->sensor_descr);
        $this->assertEquals(45, $sensor->sensor_current);
        $this->assertNull($sensor->sensor_limit_warn);

        // ipmitool reports nothing when the BMC is not responding, the sensors are kept
        Process::fake(fn (): string => '');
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

    public function testPollUsesTheSdrFromTheIpmiCheck(): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', false);
        $module = new Sensors;
        Sensor::factory()->create(['device_id' => $this->device->device_id, 'poller_type' => 'ipmi', 'sensor_class' => 'temperature', 'sensor_index' => '0', 'sensor_type' => 'ipmi', 'sensor_descr' => 'CPU Temp']);
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()->with('ipmi', ['sensor' => 47], [
            'sensor_class' => 'temperature',
            'sensor_type' => 'ipmi',
            'sensor_descr' => 'CPU Temp',
        ], Mockery::any());

        $os = $this->os();
        $this->assertTrue($module->shouldPoll($os));
        $module->poll($os, new Datastore([$store]));

        // the check reads the records, polling does not run ipmitool again
        Process::assertRanTimes(fn (PendingProcess $process): bool => in_array('sdr', (array) $process->command), 1);
        Process::assertDidntRun(fn (PendingProcess $process): bool => in_array('power', (array) $process->command));
        $this->assertEquals(47, $this->device->sensors()->where('sensor_descr', 'CPU Temp')->value('sensor_current'));
    }

    public function testAgentHddtempDiscoverAndPoll(): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', false);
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
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()->with('sensor', ['sensor' => 37], [
            'sensor_class' => 'temperature',
            'sensor_type' => 'hddtemp',
            'sensor_descr' => '/dev/sda: WDC WD1003FBYX',
            'sensor_index' => '1',
        ], Mockery::any());

        $this->assertTrue($module->shouldPoll($os));
        $module->poll($os, new Datastore([$store]));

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

    /**
     * Each source guards its queries, a source that is not answered does not remove its sensors
     */
    public function testEachSnmpSourceKeepsItsSensorsWhenTheDeviceDoesNotAnswer(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $sources = ['entity-sensor', 'linux', 'lm-sensors', 'rpigpiomonitor', 'server-hardware', 'ups-nut', 'yaml'];
        foreach ($sources as $source) {
            Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_index' => $source, 'sensor_source' => $source]);
        }
        $this->fakeSnmpTimeout(fn (array $oids): bool => ! in_array('SNMPv2-MIB::sysObjectID.0', $oids));

        (new Sensors)->discover($os);

        $this->assertEqualsCanonicalizing($sources, Sensor::where('device_id', $os->getDeviceId())->pluck('sensor_source')->all());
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

    public function testCustomOidIsDiscoveredAndSeededFromTheCustomoidModuleFile(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $oid = '.1.3.6.1.4.1.9999.1.0';
        $customoid = Customoid::create([
            'device_id' => $os->getDeviceId(),
            'customoid_descr' => 'Queue depth',
            'customoid_oid' => ltrim($oid, '.'),
            'customoid_class' => 'count',
            'customoid_unit' => 'msgs',
            'customoid_datatype' => 'GAUGE',
            'customoid_divisor' => 10,
            'customoid_passed' => 1,
        ]);
        Customoid::create(['device_id' => $os->getDeviceId(), 'customoid_descr' => 'Untested', 'customoid_oid' => '.1.3.6.1.4.1.9999.2.0', 'customoid_passed' => 0]);
        $this->fakeSnmp(fn (array $oids): ?RawSnmpResponse => in_array($oid, $oids) ? new RawSnmpResponse("$oid = 45 msgs", '', 0) : null);

        (new Sensors)->discover($os);

        $sensor = Sensor::where('device_id', $os->getDeviceId())->where('sensor_source', 'custom')->sole();
        $this->assertSame($oid, $sensor->sensor_oid);
        $this->assertSame('Queue depth (msgs)', $sensor->sensor_descr);

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->with('sensor', ['sensor' => 4.5], Mockery::any(), Mockery::capture($meta));
        (new Sensors)->poll($os, $datastore);

        $arguments = $meta['rrd_def']->getArguments();
        $this->assertStringEndsWith('customoid-Queue_depth.rrd', $arguments[1]);
        $this->assertSame('DS:sensor=oid_value[1]:GAUGE:600:U:U', $arguments[2]);
        $this->assertSame((string) $customoid->customoid_id, (string) $sensor->sensor_index);
    }

    public function testUnansweredCustomOidDoesNotStopOtherSensors(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $common = ['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_current' => 37];
        $own = Sensor::factory()->create($common + ['sensor_oid' => '.1.3.6.1.4.1.2021.13.16.2.1.3.1']);
        $custom = Sensor::factory()->create($common + ['sensor_oid' => '.1.3.6.1.4.1.9999.1.0', 'sensor_source' => 'custom']);
        $this->fakeSnmp(fn (array $oids): RawSnmpResponse => in_array($custom->sensor_oid, $oids)
            ? new RawSnmpResponse('', 'Timeout: No Response from 192.0.2.1', 1)
            : new RawSnmpResponse("$own->sensor_oid = 25", '', 0));

        (new Sensors)->poll($os, Mockery::mock(WriteInterface::class)->shouldIgnoreMissing());

        $this->assertSame([25.0, 37.0], [$own->refresh()->sensor_current, $custom->refresh()->sensor_current]);
    }

    public function testCustomOidWithMissingMibKeepsItsSensor(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $customoid = Customoid::create(['device_id' => $os->getDeviceId(), 'customoid_descr' => 'Load', 'customoid_oid' => 'NO-SUCH-MIB::load.0', 'customoid_class' => 'count', 'customoid_datatype' => 'GAUGE', 'customoid_passed' => 1]);
        $sensor = Sensor::factory()->create(['device_id' => $os->getDeviceId(), 'poller_type' => 'snmp', 'sensor_class' => 'count', 'sensor_type' => 'custom', 'sensor_source' => 'custom', 'sensor_index' => $customoid->customoid_id, 'sensor_oid' => '.1.3.6.1.4.1.9999.1.0']);

        new CustomSensors($os->getDevice())->sync();

        $this->assertSame([$sensor->sensor_id], Sensor::where('device_id', $os->getDeviceId())->pluck('sensor_id')->all());
        $this->assertSame('.1.3.6.1.4.1.9999.1.0', $sensor->refresh()->sensor_oid);
    }

    public function testCustomOidIsNotAdjustedByTheOs(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $device = $os->getDevice();
        $device->update(['os' => 'geist-watchdog']); // converts its own temperatures from fahrenheit
        $common = ['device_id' => $device->device_id, 'poller_type' => 'snmp', 'sensor_class' => 'temperature', 'sensor_divisor' => 10];
        $own = Sensor::factory()->create($common + ['sensor_oid' => '.1.3.6.1.4.1.21239.5.2.3.1.1.6.1']);
        $custom = Sensor::factory()->create($common + ['sensor_oid' => '.1.3.6.1.4.1.9999.1.0', 'sensor_source' => 'custom', 'user_func' => 'fahrenheit_to_celsius']);
        $this->fakeSnmp(fn (array $oids): RawSnmpResponse => new RawSnmpResponse(implode("\n", array_map(
            fn (string $oid): string => "$oid = " . (str_contains($oid, 'temperatureUnits') ? 0 : 770), $oids)), '', 0));

        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        (new Sensors)->poll(OS::make($deviceArray), Mockery::mock(WriteInterface::class)->shouldIgnoreMissing());

        $this->assertSame([25.0, 25.0], [$own->refresh()->sensor_current, $custom->refresh()->sensor_current]);
    }

    #[TestWith([false, true, false, 'Receive Power', '1085', '1085'], 'legacy index key')]
    #[TestWith([false, true, true, 'Receive Power', '1085', 'Receive_Power'], 'legacy description key')]
    #[TestWith([false, true, false, null, '1085', '1085'], 'missing description')]
    #[TestWith([false, true, true, 'Receive Power', null, 'Receive_Power'], 'missing index')]
    #[TestWith([false, false, false, 'Receive Power', '1085', '1085'], 'legacy ignores labels setting')]
    #[TestWith([true, true, false, 'Receive Power', '1085', '1085'], 'canonical index key')]
    #[TestWith([true, true, true, 'Receive Power', '1085', 'Receive_Power'], 'canonical description key')]
    #[TestWith([true, true, false, null, '1085', '1085'], 'canonical missing description')]
    #[TestWith([true, false, false, 'Receive Power', '1085', '1085'], 'canonical index key without labels')]
    #[TestWith([true, false, true, 'Receive Power', '1085', 'Receive_Power'], 'canonical description key without labels')]
    public function testSnmpSensorInfluxTagsAndRrdPath(bool $canonical, bool $labels, bool $byDescription, ?string $description, ?string $index, string $rrdKey): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', $canonical);
        LibrenmsConfig::set('datastore.descriptive_labels', $labels);
        LibrenmsConfig::set('os.linux.sensor_descr', $byDescription);
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $hostname = $os->getDevice()->hostname;
        $oid = '.1.3.6.1.4.1.2021.13.16.2.1.3.1';
        Sensor::factory()->create([
            'device_id' => $os->getDeviceId(),
            'poller_type' => 'snmp',
            'sensor_class' => 'dbm',
            'sensor_type' => 'cisco-entity-sensor',
            'sensor_descr' => $description,
            'sensor_index' => $index,
            'sensor_oid' => $oid,
        ]);
        $this->fakeSnmp(fn (array $oids): ?RawSnmpResponse => in_array($oid, $oids) ? new RawSnmpResponse("$oid = -2", '', 0) : null);

        $database = Mockery::mock(Database::class);
        $database->shouldReceive('writePoints')->once()->with(Mockery::capture($points), 's');
        $rrdBackend = $this->mock(RrdBackendInterface::class);
        $rrdBackend->shouldReceive('update')->once()->with(Mockery::capture($rrdPath), [-2], null);
        $datastore = new Datastore([new InfluxDB($database), new Rrd]);

        (new Sensors)->poll($os, $datastore);
        $datastore->terminate();

        $this->assertCount(1, $points);
        $this->assertSame('sensor', $points[0]->getMeasurement());
        $this->assertSame(['sensor' => -2.0], $points[0]->getFields());
        $key = $byDescription ? ['descr' => $description] : ['index' => $index];
        $label = $byDescription ? ['index' => $index] : ['descr' => $description];
        $this->assertSame($canonical ? [
            'hostname' => $hostname,
            'class' => 'dbm',
            'type' => 'cisco-entity-sensor',
            ...$key,
            ...($labels ? array_filter($label, fn (?string $value): bool => $value !== null) : []),
        ] : [
            'hostname' => $hostname,
            'sensor_class' => 'dbm',
            'sensor_type' => 'cisco-entity-sensor',
            'sensor_descr' => $description ?? '_blank_',
            'sensor_index' => $index ?? '_blank_',
        ], $points[0]->getTags());
        $this->assertInstanceOf(RrdPath::class, $rrdPath);
        $this->assertSame("$hostname/sensor-dbm-cisco-entity-sensor-$rrdKey.rrd", $rrdPath->relativePath());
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
            $datastore->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields): bool => $fields == ['sensor' => 7.4]);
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

    /**
     * An SNMP data source with a working source and a broken source that throws the failure
     */
    private function sourcesOs(?Throwable $failure = null): OS
    {
        $device = $this->device->toArray();
        $source = new class($device, $failure ?? new RuntimeException('broken')) extends OS
        {
            public function __construct(array $device, private readonly Throwable $failure)
            {
                parent::__construct($device);
            }

            /**
             * @return Collection<int, Sensor>
             */
            #[DiscoversSensors('working', SensorType::State, SensorType::Temperature)]
            protected function discoverWorkingSensors(): Collection
            {
                return new Collection([new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => '.1.3.6.1.4.1.2021.13.16.2.1.3.2',
                    'sensor_index' => 'new',
                    'sensor_type' => 'test',
                    'sensor_descr' => 'Temperature',
                    'sensor_current' => 40,
                ])]);
            }

            /**
             * @return Collection<int, Sensor>
             */
            #[DiscoversSensors('broken', SensorType::State, SensorType::Temperature)]
            protected function discoverBrokenSensors(): Collection
            {
                throw $this->failure;
            }

            public function discoverEntitySensors(): Collection
            {
                return new Collection;
            }

            public function discoverUpsMibSensors(): Collection
            {
                return new Collection;
            }

            public function discoverLmSensors(): Collection
            {
                return new Collection;
            }

            protected function discoverLegacySensors(array $types): Collection
            {
                return new Collection;
            }

            public function discoverYamlSensors(array $types): Collection
            {
                return new Collection;
            }
        };
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($this->device);
        $os->shouldReceive('dataSource')->andReturnUsing(fn (PollingMethodType $method): ?object => $method === PollingMethodType::Snmp ? $source : null);

        return $os;
    }

    private function os(): OS
    {
        // simulate a fresh discovery/poller run
        $device = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($device);
    }
}
