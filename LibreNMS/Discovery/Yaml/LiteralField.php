<?php

declare(strict_types=1);

/*
 * LiteralField.php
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @package    LibreNMS
 * @link       http://librenms.org
 * @copyright  2025 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Discovery\Yaml;

class LiteralField extends YamlDiscoveryField
{
    /**
     * @param  array<string, mixed>  $yaml
     * @param  YamlSnmpData|array<int|string, mixed>  $data
     */
    public function calculateValue(array $yaml, YamlSnmpData|array $data, string $index, int $count): void
    {
        $this->value = $yaml[$this->key] ?? $this->default;
    }
}
