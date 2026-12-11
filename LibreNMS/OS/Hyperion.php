<?php

/**
 * Hyperion.php
 *
 * Bitstream Hyperion
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Facades\PortCache;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Discovery\Neighbors\NeighborParser;
use LibreNMS\Enum\LldpPortIdSubtype;
use LibreNMS\OS;
use LibreNMS\Util\Mac;
use SnmpQuery;

class Hyperion extends OS
{
    /**
     * Populate per-index DDMI port labels from PortCache (offset by 1000000) without extra SNMP walks.
     *
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     * @return array<string, array<int|string, mixed>>
     */
    protected function walkSensorYaml(array $yaml): array
    {
        $walked = parent::walkSensorYaml($yaml);

        foreach ($walked['MIB-DDMI::ddmiStatusInterfaceTable'] ?? [] as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $portNumber = $entry['MIB-DDMI::ddmiStatusInterfaceIfIndex'] ?? null;
            if (! is_numeric($portNumber)) {
                continue;
            }

            $port = PortCache::getByIfIndex((int) $portNumber + 1000000, $this->getDeviceId());
            $walked['hyperion_ddmi_port'][$index] = $port?->ifDescr ?: "Port $portNumber";
        }

        return $walked;
    }

    /**
     * Hyperion firmware reports LLDP neighbors in the vendor MIB-LLDP only,
     * fall back to LLDP-MIB if that table is empty.
     *
     * @return Collection<int, Neighbor>
     */
    public function discoverNeighbors(): Collection
    {
        $neighbors = $this->discoverVendorLldpNeighbors();

        return $neighbors->isNotEmpty() ? $neighbors : parent::discoverNeighbors();
    }

    /**
     * @return Collection<int, Neighbor>
     */
    private function discoverVendorLldpNeighbors(): Collection
    {
        return SnmpQuery::walk('MIB-LLDP::lldpStatusNeighborsInformationTable')
            ->mapTable(function (array $entry, int|string|null $ifIndex = null, int|string|null $medIndex = null): ?Neighbor {
                if ($ifIndex === null || $medIndex === null) {
                    return null; // invalid index
                }

                $portId = NeighborParser::parseText((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationPortId'] ?? ''));
                $parsedPortMac = Mac::parse($portId);
                $portMac = $parsedPortMac->isValid() && $parsedPortMac->hex() !== '000000000000' ? $parsedPortMac->hex() : null;
                $chassisId = $entry['MIB-LLDP::lldpStatusNeighborsInformationChassisId'] ?? null;

                return new Neighbor(
                    protocol: 'lldp',
                    localPortId: PortCache::getIdFromIfIndex((int) $ifIndex, $this->getDeviceId()),
                    sysName: NeighborParser::parseName((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationSystemName'] ?? '')),
                    sysDescr: NeighborParser::parseText((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationSystemDescription'] ?? '')),
                    chassisMac: NeighborParser::parseMac(is_scalar($chassisId) ? (string) $chassisId : null),
                    portId: $portId,
                    portIdSubtype: $portMac === null ? LldpPortIdSubtype::InterfaceName : LldpPortIdSubtype::MacAddress,
                    portDescr: NeighborParser::parseText((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationPortDescription'] ?? '')),
                    portMac: $portMac,
                );
            })->filter()->values();
    }
}
