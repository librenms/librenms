<?php

/**
 * PortsStack.php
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
 * @copyright  2024 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\PortStack;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\Traits\RequiresPollingMethod;

class PortsStack implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    /**
     * @inheritDoc
     */
    public function dependencies(): array
    {
        return ['ports'];
    }

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    /**
     * @inheritDoc
     */
    public function discover(OS $os): void
    {
        $this->update($os, removeDroppedMembers: true);
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        $this->update($os, removeDroppedMembers: false);
    }

    private function update(OS $os, bool $removeDroppedMembers): void
    {
        $device = $os->getDevice();
        $data = \SnmpQuery::enumStrings()->walk('IF-MIB::ifStackStatus');

        if ($data->hasConnectionError()) {
            return;
        }

        if ($data->isValid()) {
            $portStacks = $data->mapTable(function ($data, $lowIfIndex, $highIfIndex = null) use ($device): ?PortStack {
                if ($highIfIndex === null) {
                    Log::debug('Skipping ' . $lowIfIndex . ' due to bad table index from the device');

                    return null;
                }
                if ($lowIfIndex == '0' || $highIfIndex == '0') {
                    return null;  // we don't care about the default entries for ports that have stacking enabled
                }

                return new PortStack([
                    'high_ifIndex' => $highIfIndex,
                    'high_port_id' => PortCache::getIdFromIfIndex($highIfIndex, $device),
                    'low_ifIndex' => $lowIfIndex,
                    'low_port_id' => PortCache::getIdFromIfIndex($lowIfIndex, $device),
                    'ifStackStatus' => $data['IF-MIB::ifStackStatus'],
                ]);
            });
            $device->forgetAttrib('ports_stack_lag_mib');
        } elseif ($data->exitCode !== 0) {
            return;
        } else {
            // Fall back to IEEE 802.3ad LAG-MIB; ifStackTable is not implemented on some platforms (e.g. Cisco NX-OS).
            $data = \SnmpQuery::walk('IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID');
            if ($data->exitCode !== 0) {
                return; // a partial walk looks like dropped members
            }
            $portStacks = $data->mapTable(function ($row, $memberIfIndex) use ($device): ?PortStack {
                $aggregator = (int) ($row['IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID'] ?? 0);
                if ($aggregator === 0 || $aggregator == $memberIfIndex) {
                    return null; // not in a LAG, an individual port selects itself on some devices
                }

                // Store the aggregator on the low side to match the ifStackTable
                // path above, otherwise stackParent()/stackChildren() come out inverted.
                return new PortStack([
                    'high_ifIndex' => $memberIfIndex,
                    'high_port_id' => PortCache::getIdFromIfIndex($memberIfIndex, $device),
                    'low_ifIndex' => $aggregator,
                    'low_port_id' => PortCache::getIdFromIfIndex($aggregator, $device),
                    'ifStackStatus' => 'active',
                ]);
            })->filter();

            // the attribute tells that the stored rows are LAG members and not from an ifStackTable
            if ($device->hasAttrib('ports_stack_lag_mib')) {
                $portStacks = $portStacks->merge($this->droppedLagMembers($device, $portStacks, $removeDroppedMembers));
            } elseif ($portStacks->isEmpty()) {
                return;
            } else {
                $device->setAttrib('ports_stack_lag_mib', 'true');
            }
        }

        ModuleModelObserver::observe(PortStack::class);
        $this->syncModels($device, 'portsStack', $portStacks->filter());
    }

    /**
     * The LAG-MIB has no row for a member that left its bundle. Keep it as notInService so it can be
     * alerted on, until discovery removes it.
     *
     * @param  Collection<int, PortStack>  $reported
     * @return Collection<int, PortStack>
     */
    private function droppedLagMembers(Device $device, Collection $reported, bool $removeDroppedMembers): Collection
    {
        $dropped = new Collection;
        $reported = $reported->keyBy('high_ifIndex');

        foreach ($device->portsStack as $member) {
            $wasDropped = $member->ifStackStatus === 'notInService';

            if ($reported->has($member->high_ifIndex)) {
                if ($wasDropped) {
                    $this->logMember($device, $reported->get($member->high_ifIndex), 'rejoined', Severity::Info);
                }
            } elseif ($wasDropped && $removeDroppedMembers) {
                $this->logMember($device, $member, 'was removed from', Severity::Notice);
            } else {
                if (! $wasDropped) {
                    $this->logMember($device, $member, 'dropped out of', Severity::Warning);
                }
                $dropped->push($member->replicate()->fill(['ifStackStatus' => 'notInService']));
            }
        }

        return $dropped;
    }

    private function logMember(Device $device, PortStack $portStack, string $event, Severity $severity): void
    {
        $member = PortCache::get($portStack->high_port_id)?->getShortLabel() ?? "ifIndex $portStack->high_ifIndex";
        $aggregator = PortCache::get($portStack->low_port_id)?->getShortLabel() ?? "ifIndex $portStack->low_ifIndex";

        Eventlog::log("LAG member $member $event $aggregator", $device, 'interface', $severity, $portStack->high_port_id);
    }

    public function dataExists(Device $device): bool
    {
        return $device->portsStack()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        $device->forgetAttrib('ports_stack_lag_mib');

        return $device->portsStack()->delete();
    }

    /**
     * @inheritDoc
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'ports_stack' => $device->portsStack()
                ->orderBy('high_ifIndex')->orderBy('low_ifIndex')
                ->get(['high_ifIndex', 'low_ifIndex', 'ifStackStatus']),
        ];
    }
}
