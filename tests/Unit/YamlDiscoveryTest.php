<?php

declare(strict_types=1);

/**
 * YamlDiscoveryTest.php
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
 * @copyright  2025 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use LibreNMS\Discovery\Yaml\OidField;
use LibreNMS\Discovery\Yaml\YamlDiscoveryField;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Tests\TestCase;

final class YamlDiscoveryTest extends TestCase
{
    public function testYamlDiscoveryFieldCalculateValue(): void
    {
        $field = new YamlDiscoveryField('test');

        $field->calculateValue([], new YamlSnmpData, '0', 0);
        $this->assertNull($field->value);

        $field->calculateValue(['test' => 'MIB::oid'], new YamlSnmpData, '0', 0);
        $this->assertSame('MIB::oid', $field->value);

        $field->calculateValue(['test' => 'MIB::oid'], new YamlSnmpData(scalars: ['MIB::oid' => 'value']), '0', 0);
        $this->assertSame('value', $field->value);

        $field->calculateValue(['test' => '{{ $index }} {{ MIB::oid }} {{ count }} {{ $missing }}'], new YamlSnmpData(['MIB::table' => ['1' => ['MIB::oid' => 'value']]]), '1', 0);
        $this->assertSame('1 value 0 ', $field->value);

        $field->calculateValue(['test' => "{{ MIB::oid|upper }} {{ MIB::missing|upper|default('none') }}"], new YamlSnmpData(['MIB::table' => ['1' => ['MIB::oid' => 'value']]]), '1', 0);
        $this->assertSame('VALUE none', $field->value);

        $field->calculateValue(['test' => '<{{ $key }}>'], new YamlSnmpData(['MIB::table' => ['1' => ['key' => 'value']]]), '1', 0);
        $this->assertSame('<value>', $field->value);

        $field->calculateValue(['test' => 'MIB::oid'], new YamlSnmpData(['MIB::table' => ['13' => ['MIB::oid' => 'value']]]), '13', 0);
        $this->assertSame('value', $field->value);

        $field->calculateValue(['test' => 'MIB::oid'], new YamlSnmpData(['MIB::table' => ['13' => ['MIB::oid' => 'value']]]), '13', 0);
        $this->assertSame('value', $field->value);

        $field = new YamlDiscoveryField('test', default: '42');
        $field->calculateValue([], new YamlSnmpData(scalars: ['default' => 14]), '0', 0);
        $this->assertSame('42', $field->value);

        $field = new OidField('oidtest');
        $field->calculateValue(['oidtest' => '.1.1.1.1.1'], new YamlSnmpData(scalars: ['.1.1.1.1.1' => '-6']), '0', 0);
        $this->assertSame(-6, $field->value);

        $field->calculateValue(['oidtest' => '1'], new YamlSnmpData(scalars: ['.1.2' => '-6']), '0', 0);
        $this->assertSame(1, $field->value);

        $field->calculateValue(['oidtest' => 'MIB::oid'], new YamlSnmpData(['MIB::table' => ['2.3' => ['MIB::oid' => '43%']]]), '2.3', 0);
        $this->assertSame(43, $field->value);

        $field->calculateValue(['oidtest' => 'missing'], new YamlSnmpData(['MIB::table' => ['2.3' => ['MIB::oid' => '41']]]), '2.3', 0);
        $this->assertNull($field->value);

        $field->calculateValue(['oidtest' => 'missing'], new YamlSnmpData(['MIB::table' => ['2.3' => ['MIB::oid' => 'non-numeric']]]), '2.3', 0);
        $this->assertNull($field->value);
    }
}
