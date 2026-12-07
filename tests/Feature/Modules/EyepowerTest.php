<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Actions\Device\CheckDeviceAvailability;
use App\Actions\Device\DiscoverDeviceMetadata;
use App\Actions\Device\DiscoverDevicePollingMethods;
use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\EyepowerClient;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;

final class EyepowerTest extends InMemoryDbTestCase
{
    use FakesPollingMethods;

    public function testNativeMethodDiscoversAndPollsSensors(): void
    {
        $device = Device::factory()->create(['os' => 'eyepower', 'hostname' => '127.0.0.1']);
        DevicePollingMethod::factory()->for($device)->create([
            'method_type' => PollingMethodType::Icmp,
            'affects_availability' => true,
        ]);
        $this->fakeMethod(\LibreNMS\Polling\Method\Methods\IcmpPollingMethod::class, true);

        [$port, $pid] = $this->peer();
        $method = DevicePollingMethod::factory()->for($device)->create([
            'method_type' => PollingMethodType::Eyepower,
            'affects_availability' => false,
            'settings' => ['port' => $port],
        ]);
        $os = $this->os($device);
        $sensors = new Sensors;
        try {
            $this->assertTrue(app(CheckDeviceAvailability::class)->execute($os->getMethodResults()));
            $this->assertTrue($sensors->shouldDiscover($os));
            $sensors->discover($os);
            $os->getMethodResults()->saveCheckedMethods();
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertTrue($method->fresh()->last_check_successful);
        $this->assertSame(36, $device->sensors()->count());
        $this->assertEquals(230.1, $device->sensors()->where('sensor_class', 'voltage')->where('sensor_index', 'input_main')->sole()->sensor_current);
        $this->assertEquals(0, $device->sensors()->where('sensor_class', 'current')->where('sensor_index', 'outlet_01')->sole()->sensor_current);
        $this->assertEquals(25, $device->sensors()->where('sensor_class', 'power')->where('sensor_index', 'outlet_01')->sole()->sensor_current);

        $store = Mockery::mock(WriteInterface::class);
        $store->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $measurement === 'sensor' && $fields == ['sensor' => 27] && $tags['class'] === 'temperature' && $tags['index'] === 'internal');
        $store->shouldReceive('write')->times(35)->withArgs(fn ($measurement, $fields, $tags) => $measurement === 'sensor' && ! ($tags['class'] === 'temperature' && $tags['index'] === 'internal'));
        $sensors->poll($os, $store);

        [$port, $pid] = $this->peer('short');
        $method->update(['settings' => ['port' => $port]]);
        $os = $this->os($device);
        try {
            $this->assertTrue(app(CheckDeviceAvailability::class)->execute($os->getMethodResults()));
            $this->assertFalse($sensors->shouldDiscover($os));
            $this->assertFalse($sensors->shouldPoll($os));
            $os->getMethodResults()->saveCheckedMethods();
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertFalse($method->fresh()->last_check_successful);
        $this->assertStringContainsString('too short', $method->fresh()->last_check_message);
        $this->assertSame(36, $device->sensors()->count());
    }

    /**
     * @param  list<string>  $available
     */
    #[TestWith([255, 255, []])]
    #[TestWith([0, 255, ['temperature']])]
    #[TestWith([255, 0, ['humidity']])]
    public function testAbsentExternalReadingsAreOmittedFromDiscoveryAndPolling(int $temperature, int $humidity, array $available): void
    {
        [$port, $pid] = $this->peer(temperature: $temperature, humidity: $humidity);
        $device = new Device(['hostname' => '127.0.0.1']);
        $method = new \LibreNMS\Polling\Method\Methods\EyepowerPollingMethod;
        $config = $method->config($device, new DevicePollingMethod(['settings' => ['port' => $port]]));
        try {
            $result = $method->probe($device, $config);
            $this->assertTrue($result->isSuccess());
            $source = $method->dataSource($device, $config, $result);
            $discovered = $source->discoverSensors([\LibreNMS\Enum\SensorType::Temperature, \LibreNMS\Enum\SensorType::Humidity]);
            $this->assertSame($available, $discovered->where('sensor_index', 'external')->pluck('sensor_class')->values()->all());

            $sensors = new \Illuminate\Database\Eloquent\Collection;
            $expected = [];
            foreach ([1 => 'temperature', 2 => 'humidity'] as $id => $class) {
                $sensor = new \App\Models\Sensor(['sensor_class' => $class, 'sensor_index' => 'external']);
                $sensor->sensor_id = $id;
                $sensors->push($sensor);
                if (in_array($class, $available, true)) {
                    $expected[$id] = 0;
                }
            }
            $this->assertSame($expected, $source->pollSensors($sensors));
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    #[TestWith(['generic', 1])]
    #[TestWith(['eyepower', 1])]
    #[TestWith(['generic', 0])]
    public function testEnrollmentUsesTheSuccessfulProbeSerial(string $os, int $expected): void
    {
        [$port, $pid] = $this->peer($expected ? 'success' : 'bad-checksum');
        $device = new Device(['os' => $os, 'hostname' => '127.0.0.1', 'serial' => 'existing']);
        $methods = collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Eyepower,
            'enabled' => true,
            'settings' => ['port' => $port],
        ])]);

        try {
            $methods = app(DiscoverDevicePollingMethods::class)->execute($device, $methods, pingFallback: true);
            $device->setRelation('pollingMethods', $methods);
            app(DiscoverDeviceMetadata::class)->execute($device, $methods);
            $this->assertCount($expected, $methods);
            $this->assertSame($expected ? 'eyepower' : $os, $device->os);
            $this->assertSame($expected ? '1012349F' : 'existing', $device->serial);
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    /** @param list<int|float> $expectedBackup */
    #[TestWith([0xffff, []])]
    #[TestWith([0, [0]])]
    #[TestWith([2301, [230.1]])]
    public function testDecodesSignedTemperaturesAndPowerAndOmitsInvalidBackupVoltage(int $backup, array $expectedBackup): void
    {
        [$port, $pid] = $this->peer(temperature: 0xfe, internalTemperature: 0xff, backupVoltage: $backup);
        try {
            $sensors = (new EyepowerClient)->read('127.0.0.1', $port, 5)['sensors'];
            $this->assertSame(['Internal', -1], $sensors['temperature']['internal']);
            $this->assertSame(['External', -2], $sensors['temperature']['external']);
            $this->assertSame(['Outlet 1', 25], $sensors['power']['outlet_01']);
            $this->assertSame(['Outlet 2', 0], $sensors['power']['outlet_02']);
            $this->assertSame(['Outlet 3', 1.5], $sensors['power']['outlet_03']);
            $this->assertSame($expectedBackup, array_slice($sensors['voltage']['input_backup'] ?? [], 1));
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    #[TestWith(['bad-checksum', 'Invalid EyePower reply checksum'])]
    #[TestWith(['missing-checksum', 'too short'])]
    #[TestWith(['eof', 'closed the connection'])]
    #[TestWith(['oversize', 'frame size limit'])]
    #[TestWith(['malformed', 'Invalid EyePower reply framing'])]
    #[TestWith(['timeout', 'timed out'])]
    public function testProbeRejectsIncompleteReplies(string $mode, string $message): void
    {
        [$port, $pid] = $this->peer($mode);
        $method = new \LibreNMS\Polling\Method\Methods\EyepowerPollingMethod;
        $device = new Device(['hostname' => '127.0.0.1']);
        try {
            $result = $method->probe($device, $method->config($device, new DevicePollingMethod([
                'settings' => ['port' => $port, 'timeout' => 1],
            ])));
            $this->assertFalse($result->isSuccess());
            $this->assertStringContainsString($message, $result->errorMessage());
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    private function os(Device $device): OS
    {
        DeviceCache::setPrimary($device->device_id);
        $attributes = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($attributes);
    }

    /** @return array{int, int} */
    private function peer(string $mode = 'success', int $temperature = 0, int $humidity = 0, int $internalTemperature = 27, int $backupVoltage = 0): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);
        if ($pid !== 0) {
            fclose($listener);

            return [$port, $pid];
        }

        $socket = stream_socket_accept($listener, 5);
        fclose($listener);
        if ($socket === false) {
            exit(1);
        }
        stream_set_timeout($socket, 5);
        $serial = "\xfa\x21\x10\x12\x34\x9f";
        $env = str_pad("\xfa\x81", 22, "\0");
        $env[15] = chr($internalTemperature);
        $env[18] = chr($temperature);
        $env[21] = chr($humidity);
        $measurements = str_pad("\xfb\x41\x08\xfd" . pack('n', $backupVoltage), 52, "\0");
        $power = str_pad("\xfb\x42\x80\x19\x80\x00\x00\x0f", 32, "\0");
        foreach ([
            '1002fa211b1003' => $serial,
            '1002fa81017c1003' => $env,
            '1002fb413c1003' => $measurements,
            '1002fb423d1003' => $power,
        ] as $expected => $body) {
            $packet = hex2bin($expected);
            if (stream_get_contents($socket, strlen($packet)) !== $packet) {
                exit(2);
            }
            $checksum = array_sum(unpack('C*', $body)) & 0xff;
            if ($mode !== 'missing-checksum') {
                $body .= chr($mode === 'bad-checksum' ? $checksum ^ 1 : $checksum);
            }
            $reply = "\x10\x02" . str_replace("\x10", "\x10\x10", $body) . "\x10\x03";
            if ($expected === '1002fb423d1003' && $mode === 'short') {
                $reply = "\x10\x02\0\x10\x03";
            } elseif ($mode === 'eof') {
                fwrite($socket, "\x10\x02");
                fclose($socket);
                exit(0);
            } elseif ($mode === 'oversize') {
                $reply = "\x10\x02" . str_repeat('a', 1024);
            } elseif ($mode === 'malformed') {
                $reply = "\x10\x02\x10\x01";
            } elseif ($mode === 'timeout') {
                exit(fread($socket, 1) === '' && feof($socket) ? 0 : 3);
            }
            fwrite($socket, $reply[0]);
            fwrite($socket, substr($reply, 1));
            if (in_array($mode, ['oversize', 'malformed', 'bad-checksum', 'missing-checksum'], true)) {
                break;
            }
        }
        exit(fread($socket, 1) === '' && feof($socket) ? 0 : 3);
    }
}
