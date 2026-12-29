<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\OS;
use LibreNMS\OS\Zyxelnwa;
use LibreNMS\Tests\TestCase;
use Mockery;

final class ZyxelnwaTest extends TestCase
{
    public function testFrequencyDependsOnTheRadioBand(): void
    {
        $radios = [
            1 => ['mode' => '1', 'channel' => '1', 'frequency' => 2412],
            2 => ['mode' => '2', 'channel' => '36', 'frequency' => 5180],
            3 => ['mode' => '3', 'channel' => '1', 'frequency' => 5955],
            4 => ['mode' => '3', 'channel' => '21', 'frequency' => 6055],
            5 => ['mode' => '3', 'channel' => '51', 'frequency' => 6255],
            6 => ['mode' => '3', 'channel' => '0', 'frequency' => 0],
        ];

        $values = [];
        $sensors = [];
        foreach ($radios as $index => $radio) {
            $values["ZYXEL-ES-WIRELESS::wlanCurrentChannel[$index]"] = $radio['channel'];
            $values["ZYXEL-ES-WIRELESS::wlanMode[$index]"] = $radio['mode'];
            $sensors[] = ['sensor_id' => $index, 'sensor_index' => $index];
        }

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('cache')->andReturnSelf();
        $query->shouldReceive('walk')->andReturn(new SnmpResponse($values));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $device = ['device_id' => 1, 'os' => 'zyxelnwa', 'hostname' => 'fixture.invalid'];
        $os = OS::make($device);
        $this->assertInstanceOf(Zyxelnwa::class, $os);

        $this->assertSame(array_map(fn (array $radio): int => $radio['frequency'], $radios), $os->pollWirelessFrequency($sensors));
    }
}
