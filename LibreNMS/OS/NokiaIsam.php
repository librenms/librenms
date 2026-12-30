<?php

/**
 * NokiaIsam.php
 *
 * Nokia ISAM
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
 *
 * @copyright  2026 Bernhard Steinert
 * @author     Bernhard Steinert <bernhard@steinert.net>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Ipv4Address;
use App\Models\Sensor;
use App\Models\StateTranslation;
use App\Models\Transceiver;
use Brick\Math\BigInteger;
use DateTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\OspfContext;
use SnmpQuery;

class NokiaIsam extends Generic implements Ipv4AddressDiscovery, OspfContext, TransceiverDiscovery
{
    /**
     * The NT board serves its ports in the ihub or the shub context, some ISAMs have neither.
     * Record which one, so polling never waits for a context the device does not have.
     */
    public function discoverHubContext(): string
    {
        $device = $this->getDevice();
        $lost = null;
        foreach (['ihub', 'shub'] as $context) {
            $response = SnmpQuery::context($context)->next('IF-MIB::ifDescr');
            if ($response->value('IF-MIB::ifDescr') !== '') {
                $device->setAttrib('ports_hub_context', $context);

                return $context;
            }
            if ($context === $device->getAttrib('ports_hub_context')) {
                $lost = $response;
            }
        }

        // A known hub that times out may be back later, stop here to keep its ports
        $lost?->throwIfConnectionError();
        $device->setAttrib('ports_hub_context', '');

        return '';
    }

    public function hubContext(): string
    {
        return $this->getDevice()->getAttrib('ports_hub_context', 'ihub');
    }

    protected function discoverPortData(): array
    {
        $rows = parent::discoverPortData();
        $hub = $this->discoverHubContext();
        if ($hub !== '') {
            $rows = array_replace_recursive($rows, $this->discoverIfMib($hub));
        }

        return $this->addCustomerAliases($rows);
    }

    protected function pollPortData(Collection $ports): array
    {
        $rows = parent::pollPortData($ports);
        $hub = $this->hubContext();
        if ($hub !== '') {
            try {
                $rows = array_replace_recursive($rows, $this->pollIfMib($ports, $hub));
            } catch (DataSourceUnavailable|SnmpException) {
                // SNMPv3 rejects a missing context, before the first discovery it is unknown if the ISAM has the ihub
            }
        }

        return $this->getDevice()->polling()->snmp()->portAssociationMode === 'ifAlias'
            ? $this->addCustomerAliases($rows)
            : $rows;
    }

    protected function cleanPortValues(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach ($row as $field => &$value) {
                if ((str_starts_with($field, 'IF-MIB::ifHC') || str_starts_with($field, 'ifHC'))
                    && is_string($value)
                    && preg_match('/^(?:[0-9a-f]{2} )+[0-9a-f]{2}$/i', $value)
                ) {
                    $value = (string) BigInteger::fromBase(str_replace(' ', '', $value), 16);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function addCustomerAliases(array $rows): array
    {
        foreach (array_intersect_key(SnmpQuery::walk('ITF-MIB-EXT::asamIfExtCustomerId')->throwIfFailed()->pluck(), $rows) as $index => $alias) {
            $rows[$index]['ifAlias'] = $alias;
        }

        return $rows;
    }

    /**
     * The ihub context has the OSPF-MIB of the default routing instance (like the IP interfaces), but not every NT has it
     *
     * @inheritDoc
     */
    public function getOspfContexts(): array
    {
        $device = $this->getDevice();
        // recorded by the port discovery, unknown until it ran
        $hub = $device->getAttrib('ports_hub_context', 'ihub');

        return $hub === 'ihub' && ! $device->vrfs->contains('context_name', 'ihub') ? ['', 'ihub'] : [''];
    }

    /**
     * ISAM keeps its IP interfaces in the ihub context (like its NT ports), the default context only has 127.x
     *
     * @return Collection<int, Ipv4Address>
     */
    public function discoverIpv4Addresses(): Collection
    {
        $ips = parent::discoverIpv4Addresses();

        if (! in_array('ihub', $this->getDevice()->getVrfContexts(), true)) {
            try {
                $ips = $ips->merge($this->discoverIpMibIpv4Addresses('ihub'));
            } catch (SnmpConnectionException $e) {
                // not every NT has the ihub context
                Log::debug('SNMP context ihub did not answer: ' . $e->getMessage());
            }
        }

        foreach ($ips->where('context_name', 'ihub') as $ip) {
            $ip->context_name = '';
        }

        return $ips;
    }

    /**
     * In PHP because the CLI names of the slots and the name of the shelf are not in the MIB.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('boards', SensorType::State, SensorType::Temperature)]
    protected function discoverBoardSensors(): Collection
    {
        $boards = SnmpQuery::walk('ASAM-EQUIP-MIB::eqptBoardTable')->throwIfConnectionError()->valuesByIndex();
        $temperatures = SnmpQuery::walk('ASAM-EQUIP-MIB::eqptBoardThermalSensorTable')->throwIfConnectionError()->valuesByIndex();
        $slotNames = $this->slotNames();
        $states = $this->boardStates();
        $sensors = new Collection;

        foreach ($boards as $slot => $board) {
            $planned = $board['ASAM-EQUIP-MIB::eqptSlotPlannedType'] ?? '';
            $actual = $board['ASAM-EQUIP-MIB::eqptSlotActualType'] ?? '';
            $error = $board['ASAM-EQUIP-MIB::eqptBoardOperError'] ?? 0;
            if ($error == 0 || ($planned === 'NOT_PLANNED' && $actual === 'EMPTY')) {
                continue;
            }

            $rack = ($board['ASAM-EQUIP-MIB::eqptBoardContainerId'] ?? 0) >> 4; // holder id: rack << 4 | shelf

            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.637.61.1.23.3.1.7.$slot",
                'sensor_index' => $slot,
                'sensor_type' => 'eqptBoardOperError',
                'sensor_descr' => ($slotNames[$slot] ?? $slot) . " $actual ($planned)",
                'sensor_current' => $error,
                'group' => match ($rack) {
                    0 => null,
                    1 => $this->shelfName(),
                    default => "Remote Shelf: $rack",
                },
            ])->withStates($states));
        }

        foreach ($temperatures as $index => $temperature) {
            if (! isset($temperature['ASAM-EQUIP-MIB::eqptBoardThermalSensorActualTemperature'])) {
                continue;
            }

            [$slot, $number] = explode('.', (string) $index);
            $slotName = $slotNames[$slot] ?? $slot;

            $sensors->push(new Sensor([
                'sensor_class' => 'temperature',
                'sensor_oid' => ".1.3.6.1.4.1.637.61.1.23.10.1.2.$index",
                'sensor_index' => "$slotName.$number-temp",
                'sensor_type' => 'nokia-isam',
                'sensor_descr' => "$slotName Sensor $number",
                'sensor_limit_warn' => $temperature['ASAM-EQUIP-MIB::eqptBoardThermalSensorTcaThresholdHigh'] ?? null,
                'sensor_limit' => $temperature['ASAM-EQUIP-MIB::eqptBoardThermalSensorShutdownThresholdHigh'] ?? null,
                'sensor_current' => $temperature['ASAM-EQUIP-MIB::eqptBoardThermalSensorActualTemperature'],
            ]));
        }

        return $sensors;
    }

    /**
     * @return list<StateTranslation>
     */
    private function boardStates(): array
    {
        return [
            StateTranslation::define('no-error', 1, Severity::Ok),
            StateTranslation::define('type-mismatch', 2, Severity::Warning),
            StateTranslation::define('board-missing', 3, Severity::Error),
            StateTranslation::define('board-installation-missing', 4, Severity::Error),
            StateTranslation::define('no-planned-board', 5, Severity::Warning),
            StateTranslation::define('waiting-for-sw', 6, Severity::Warning),
            StateTranslation::define('init-boot-failed', 7, Severity::Error),
            StateTranslation::define('init-download-failed', 8, Severity::Error),
            StateTranslation::define('init-connection-failed', 9, Severity::Error),
            StateTranslation::define('init-configuration-failed', 10, Severity::Error),
            StateTranslation::define('board-reset-protection', 11, Severity::Warning),
            StateTranslation::define('invalid-parameter', 12, Severity::Error),
            StateTranslation::define('temperature-alarm', 13, Severity::Warning),
            StateTranslation::define('tempshutdown', 14, Severity::Error),
            StateTranslation::define('defense', 15, Severity::Warning),
            StateTranslation::define('board-not-licensed', 16, Severity::Warning),
            StateTranslation::define('sem-power-fail', 17, Severity::Error),
            StateTranslation::define('sem-ups-fail', 18, Severity::Error),
            StateTranslation::define('board-in-incompatible-slot', 19, Severity::Error),
            StateTranslation::define('download-ongoing', 21, Severity::Warning),
            StateTranslation::define('unknown-error', 255, Severity::Error),
        ];
    }

    /**
     * In PHP because the power and its thresholds are strings like "-14.91 dBm".
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('sfp-power', SensorType::Dbm)]
    protected function discoverSfpPowerSensors(): Collection
    {
        $powers = SnmpQuery::walk([
            'SFP-MIB::sfpDiagRxPower',
            'SFP-MIB::sfpDiagTxPower',
        ])->throwIfConnectionError()->valuesByIndex();
        $slotNames = $this->slotNames();
        $positionBased = $this->isPositionBased();
        $sensors = new Collection;

        foreach ($powers as $index => $power) {
            [$slot, $cage] = explode('.', (string) $index);
            $slotName = $slotNames[$slot] ?? $slot;
            $cageName = $this->cageName((int) $cage);
            // existing sensor indexes only name the first four xfp cages
            $cageIndex = $cage >= 257 && $cage <= 260 ? $cageName : $cage;

            foreach (['Rx' => 7, 'Tx' => 6] as $direction => $column) {
                $value = self::parseDbm($power["SFP-MIB::sfpDiag{$direction}Power"] ?? null);
                if ($value === null) {
                    continue;
                }

                // only set when the cage has an RSSI profile
                $threshold = "SFP-MIB::sfpDiagRSSI{$direction}Power";
                $thresholds = SnmpQuery::get([
                    "{$threshold}AlmLow.$index",
                    "{$threshold}WarnLow.$index",
                    "{$threshold}WarnHigh.$index",
                    "{$threshold}AlmHigh.$index",
                ])->valuesByIndex()[$index] ?? [];

                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.637.61.1.56.5.1.$column.$index",
                    'sensor_index' => "$slotName$cageIndex-" . strtolower($direction),
                    'sensor_type' => 'nokia-isam',
                    'sensor_descr' => $slotName . ($positionBased ? $cageName : $cageIndex) . " $direction Power",
                    'sensor_limit_low' => self::parseDbm($thresholds["{$threshold}AlmLow"] ?? null),
                    'sensor_limit_low_warn' => self::parseDbm($thresholds["{$threshold}WarnLow"] ?? null),
                    'sensor_limit_warn' => self::parseDbm($thresholds["{$threshold}WarnHigh"] ?? null),
                    'sensor_limit' => self::parseDbm($thresholds["{$threshold}AlmHigh"] ?? null),
                    'sensor_current' => $value,
                    'entPhysicalIndex' => "$slot$cage",
                    'group' => 'transceiver',
                ]));
            }
        }

        return $sensors;
    }

    private static function parseDbm(?string $power): ?float
    {
        return preg_match('/^(-?\d+(?:\.\d+)?) ?dBm$/', (string) $power, $matches) ? (float) $matches[1] : null;
    }

    /**
     * @return Collection<int, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $inventory = array_filter(
            SnmpQuery::enumStrings()->walk('SFP-MIB::sfpInvAvailable')->throwIfConnectionError()->valuesByIndex(),
            fn (array $row): bool => $row['SFP-MIB::sfpInvAvailable'] !== 'cageEmpty',
        );
        if ($inventory === []) {
            return new Collection;
        }

        // walking these columns times out on the ISAM, getting them works
        $oids = [];
        foreach (array_keys($inventory) as $index) {
            array_push($oids,
                "SFP-MIB::sfpInvFiberType.$index",
                "SFP-MIB::sfpInvAluPartNumber.$index",
                "SFP-MIB::sfpInvTxWavelength.$index",
                "SFP-MIB::sfpInvMfgName.$index",
                "SFP-MIB::sfpInvMfgOUICode.$index",
                "SFP-MIB::sfpInvMfgSerialNumber.$index",
                "SFP-MIB::sfpInvMfgDate.$index",
                "SFP-MIB::sfpInvSpecificalType.$index",
            );
        }
        SnmpQuery::enumStrings()->get($oids)->throwIfConnectionError()->valuesByIndex($inventory);

        $slotNames = $this->slotNames();

        return collect($inventory)->map(function (array $row, string $index) use ($slotNames): Transceiver {
            [$slot, $cage] = explode('.', $index);
            $row = array_diff($row, ['', 'not-available', 'not-applicable', 'sfpUnknown']);
            $date = DateTime::createFromFormat('!d/m/Y', $row['SFP-MIB::sfpInvMfgDate'] ?? '');
            // the ihub names the NT ports like the CLI, e.g. nt-a:xfp:1
            $portId = isset($slotNames[$slot])
                ? PortCache::getIdFromIfName($slotNames[$slot] . $this->cageName((int) $cage), $this->getDevice())
                : null;

            return new Transceiver([
                'port_id' => $portId ?? 0,
                'index' => $index,
                'entity_physical_index' => (int) "$slot$cage", // entPhysicalIndex of the dbm sensors
                'type' => $row['SFP-MIB::sfpInvSpecificalType'] ?? null,
                'vendor' => $row['SFP-MIB::sfpInvMfgName'] ?? null,
                'oui' => $row['SFP-MIB::sfpInvMfgOUICode'] ?? null,
                'model' => $row['SFP-MIB::sfpInvAluPartNumber'] ?? null,
                'serial' => $row['SFP-MIB::sfpInvMfgSerialNumber'] ?? null,
                'date' => $date ? $date->format('Y-m-d') : null,
                'ddm' => match ($row['SFP-MIB::sfpInvAvailable']) {
                    'noError' => true,
                    'cageDoesNotSupportA2', 'sfpDoesNotSupportA2' => false,
                    default => null,
                },
                'cable' => match ($row['SFP-MIB::sfpInvFiberType'] ?? null) {
                    'singleMode' => 'SM',
                    'multiMode' => 'MM',
                    default => null,
                },
                'wavelength' => ((int) ($row['SFP-MIB::sfpInvTxWavelength'] ?? 0)) ?: null, // "1490 nm"
            ]);
        })->values();
    }

    /**
     * CLI slot names by eqptSlotId, the MIB has no object for them. Tested on ISAM 7330/56/60/62
     *
     * @return array<int, string>
     */
    private function slotNames(): array
    {
        if (! $this->isPositionBased()) {
            return [
                4352 => 'acu:1/1/',
                4353 => 'nt-a:',
                4354 => 'nt-b:',
                4355 => 'lt:1/1/1/',
                4356 => 'lt:1/1/2/',
                4357 => 'lt:1/1/3/',
                4358 => 'lt:1/1/4/',
                4359 => 'lt:1/1/5/',
                4360 => 'lt:1/1/6/',
                4361 => 'lt:1/1/7/',
                4362 => 'lt:1/1/8/',
            ];
        }

        $remoteShelves = [
            12545 => 'ctrl:3/1:',
            12547 => 'lt:3/1/1:',
            12548 => 'lt:3/1/2:',
            16641 => 'ctrl:4/1:',
            16643 => 'lt:4/1/1:',
            16644 => 'lt:4/1/2:',
            20737 => 'ctrl:5/1:',
            20739 => 'lt:5/1/1:',
            20740 => 'lt:5/1/2:',
            24833 => 'ctrl:6/1:',
            24835 => 'lt:6/1/1:',
            24836 => 'lt:6/1/2:',
            28929 => 'ctrl:7/1:',
            28931 => 'lt:7/1/1:',
            28932 => 'lt:7/1/2:',
        ];

        return match ($this->shelfType()) {
            'NFXS-B' => [
                4352 => 'ntio-1:',
                4353 => 'nt-a:',
                4354 => 'nt-b:',
                4355 => 'lt:1/1/4:',
                4356 => 'lt:1/1/5:',
                4357 => 'lt:1/1/6:',
                4358 => 'lt:1/1/7:',
                4359 => 'lt:1/1/8:',
                4360 => 'lt:1/1/9:',
                4361 => 'lt:1/1/10:',
                4362 => 'lt:1/1/11:',
                4417 => 'vlt:1/1/63:',
                4418 => 'vlt:1/1/64:',
            ] + $remoteShelves,
            'NFXR-A' => [
                4353 => 'nt:',
                4355 => 'lt:1/1/1:',
                4356 => 'lt:1/1/2:',
            ] + $remoteShelves,
            'NFXS-F' => [
                4352 => 'acu:1/1:',
                4353 => 'nt-a:',
                4354 => 'nt-b:',
                4355 => 'lt:1/1/5:',
                4356 => 'lt:1/1/6:',
                4357 => 'lt:1/1/7:',
                4358 => 'lt:1/1/8:',
                4359 => 'lt:1/1/9:',
                4360 => 'lt:1/1/10:',
                4361 => 'lt:1/1/11:',
                4362 => 'lt:1/1/12:',
                4417 => 'vlt:1/1/63:',
                4418 => 'vlt:1/1/64:',
                4481 => 'eqptSlotId:4481', // unknown card type not listed by "show equipment slot"
            ] + $remoteShelves,
            'CFXR-A' => [
                4353 => 'nt:',
                4355 => 'lt:1/1/1:',
            ],
            default => [],
        };
    }

    private function shelfName(): string
    {
        return match ($this->shelfType()) {
            'NFXS-B' => 'Shelf: ISAM 7330',
            'NFXR-A' => 'Shelf: ISAM 7356',
            'NFXS-D' => 'Shelf: ISAM 7360 (FX-16)',
            'NFXS-E' => 'Shelf: ISAM 7360 (FX-8)',
            'NFXS-F' => 'Shelf: ISAM 7360 (FX-4)',
            'CFXR-A' => 'Shelf: ISAM 7362 (DF-16GW)',
            'CFXS-C' => 'Shelf: ISAM 7362 (SF-8GW)',
            default => 'Shelf:',
        };
    }

    private function shelfType(): string
    {
        return SnmpQuery::cache()->get('ASAM-EQUIP-MIB::eqptHolderActualType.17')->throwIfConnectionError()->value();
    }

    private function isPositionBased(): bool
    {
        return SnmpQuery::cache()->get('ASAM-SYSTEM-MIB::asamPortNumberingMethodSystem.0')->throwIfConnectionError()->value() === '2';
    }

    /**
     * CLI name of an SFP cage, SFP-MIB numbers them as cage type << 8 | faceplate number
     */
    private function cageName(int $cage): string
    {
        $number = $cage & 0xFF;

        return match ($cage >> 8) {
            0 => "sfp:$number",
            1 => "xfp:$number",
            2 => "qsfp:$number",
            default => (string) $cage,
        };
    }
}
