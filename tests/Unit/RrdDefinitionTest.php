<?php

declare(strict_types=1);

/**
 * RrdDefinitonTest.php
 *
 * -Description-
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
 * @copyright  2017 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use App\Facades\LibrenmsConfig;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdPath;
use LibreNMS\Tests\TestCase;

final class RrdDefinitionTest extends TestCase
{
    public function testEmpty(): void
    {
        $this->assertEmpty((string) new RrdDefinition());
    }

    public function testWrongType(): void
    {
        $this->expectException(\LibreNMS\Exceptions\InvalidRrdTypeException::class);
        LibrenmsConfig::set('rrd.step', 300);
        LibrenmsConfig::set('rrd.heartbeat', 600);
        $def = new RrdDefinition();
        $def->addDataset('badtype', 'Something unexpected');
    }

    public function testNameEscaping(): void
    {
        LibrenmsConfig::set('rrd.step', 300);
        LibrenmsConfig::set('rrd.heartbeat', 600);
        $expected = 'DS:bad_name-is_too_lon:GAUGE:600:0:100';
        $def = RrdDefinition::make()->addDataset('b a%d$_n:a^me-is_too_lon%g.', 'GAUGE', 0, 100, 600);

        $this->assertSame($expected, (string) $def);
    }

    public function testCreation(): void
    {
        LibrenmsConfig::set('rrd.step', 300);
        LibrenmsConfig::set('rrd.heartbeat', 600);
        $expected = 'DS:pos:COUNTER:600:0:125000000000 DS:unbound:DERIVE:600:U:U';

        $def = new RrdDefinition();
        $def->addDataset('pos', 'COUNTER', 0, 125000000000);
        $def->addDataset('unbound', 'DERIVE');

        $this->assertSame($expected, (string) $def);
    }

    public function testCreationWithSource(): void
    {
        LibrenmsConfig::set('rrd.step', 300);
        LibrenmsConfig::set('rrd.heartbeat', 600);
        $def = new RrdDefinition();
        $def->addDataset('migrated', 'COUNTER', 0, 125000000000, null, 'source_ds');
        $def->addDataset('other', 'DERIVE');
        $this->assertEquals([
            'DS:migrated=source_ds:COUNTER:600:0:125000000000',
            'DS:other:DERIVE:600:U:U',
        ], $def->getArguments());

        $def->addDataset('fromfile', 'COUNTER', source_ds: 'other', source_file: RrdPath::make('host', 'old.rrd'));
        $this->assertEquals([
            '--source',
            'host/old.rrd',
            'DS:migrated=source_ds:COUNTER:600:0:125000000000',
            'DS:other:DERIVE:600:U:U',
            'DS:fromfile=other[1]:COUNTER:600:U:U',
        ], $def->getArguments());
    }

    public function testWithoutSources(): void
    {
        LibrenmsConfig::set('rrd.heartbeat', 600);
        $def = new RrdDefinition();
        $def->addDataset('a', 'COUNTER', source_ds: 'x', source_file: RrdPath::make('host', 'old.rrd'));
        $def->addDataset('b', 'COUNTER', source_ds: 'y');

        $this->assertTrue($def->hasSources());
        $this->assertSame([
            'DS:a:COUNTER:600:U:U',
            'DS:b:COUNTER:600:U:U',
        ], $def->getArguments(withSources: false));
    }

    public function testMultipleSourcesKeepIndexOrder(): void
    {
        LibrenmsConfig::set('rrd.heartbeat', 600);
        $def = new RrdDefinition();
        $def->addDataset('a', 'COUNTER', source_ds: 'x', source_file: RrdPath::make('host', 'one.rrd'));
        $def->addDataset('b', 'COUNTER', source_ds: 'y', source_file: RrdPath::make('host', 'two.rrd'));

        $this->assertSame([
            '--source', 'host/one.rrd',
            '--source', 'host/two.rrd',
            'DS:a=x[1]:COUNTER:600:U:U',
            'DS:b=y[2]:COUNTER:600:U:U',
        ], $def->getArguments());
    }

    public function testStepAndRras(): void
    {
        LibrenmsConfig::set('rrd.step', 300);
        LibrenmsConfig::set('rrd.heartbeat', 600);
        LibrenmsConfig::set('rrd_rra', ' RRA:AVERAGE:0.5:1:2016   RRA:MAX:0.5:6:1440 ');
        $def = RrdDefinition::make()->addDataset('a', 'GAUGE');

        $this->assertSame(['--step', '300', 'DS:a:GAUGE:600:U:U', 'RRA:AVERAGE:0.5:1:2016', 'RRA:MAX:0.5:6:1440'], $def->getCreateArguments());

        $def->setStep(60)->setRras(['RRA:LAST:0.5:1:10']);
        $this->assertSame(['--step', '60', 'DS:a:GAUGE:600:U:U', 'RRA:LAST:0.5:1:10'], $def->getCreateArguments());
    }

    public function testOrderValues(): void
    {
        $def = RrdDefinition::make()->addDataset('a', 'GAUGE')->addDataset('b', 'GAUGE')->addDataset('c', 'GAUGE');

        $this->assertSame([1, 2, null], $def->orderValues(['b' => 2, 'extra' => 9, 'a' => 1]));
        $this->assertSame([2, 1], $def->disableNameChecking()->orderValues(['x' => 2, 'y' => 1]));
    }
}
