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
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\Traits\RequiresPollingMethod;

class PortsStack implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    // Set while the stored rows are from the LAG-MIB and not an ifStackTable. The alert rule matches on it too.
    private const string LAG_MIB_ATTRIB = 'ports_stack_lag_mib';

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
        $this->update($os->getDevice(), removeDroppedMembers: true);
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        $this->update($os->getDevice(), removeDroppedMembers: false);
    }

    private function update(Device $device, bool $removeDroppedMembers): void
    {
        try {
            $portStacks = $this->fromIfStackTable($device) ?? $this->fromLagMib($device, $removeDroppedMembers);
        } catch (SnmpConnectionException|SnmpException $e) {
            Log::debug('Walk failed, keeping the stored port stack: ' . $e->getMessage());

            return;
        }

        if ($portStacks instanceof Collection) {
            ModuleModelObserver::observe(PortStack::class);
            $this->syncModels($device, 'portsStack', $portStacks);
        }
    }

    /**
     * @return Collection<int, PortStack>|null null when the device has no ifStackTable
     */
    private function fromIfStackTable(Device $device): ?Collection
    {
        $response = \SnmpQuery::enumStrings()->walk('IF-MIB::ifStackStatus')->throwIfFailed();
        if (! $response->isValid()) {
            return null;
        }

        $portStacks = $this->mapIfStackTable($device, $response);

        if ($device->hasAttrib(self::LAG_MIB_ATTRIB)) {
            $dropped = $device->portsStack->where('ifStackStatus', 'notInService');
            $this->reconcileMembers($device, $dropped, $portStacks, removeDroppedMembers: true);
            $device->forgetAttrib(self::LAG_MIB_ATTRIB);
        }

        return $portStacks;
    }

    /**
     * Fallback for platforms that do not bother with ifStackTable, e.g. Cisco NX-OS.
     *
     * @return Collection<int, PortStack>|null null when neither table has data
     */
    private function fromLagMib(Device $device, bool $removeDroppedMembers): ?Collection
    {
        $response = \SnmpQuery::walk('IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID')->throwIfFailed();
        $members = $this->mapLagMembers($device, $response);

        if ($device->hasAttrib(self::LAG_MIB_ATTRIB)) {
            return $this->reconcileMembers($device, $device->portsStack, $members, $removeDroppedMembers);
        }

        if ($members->isEmpty()) {
            return null;
        }

        $device->setAttrib(self::LAG_MIB_ATTRIB, 'true');

        return $members;
    }

    /**
     * @return Collection<int, PortStack>
     */
    private function mapIfStackTable(Device $device, SnmpResponse $response): Collection
    {
        return $response->mapTable(function ($row, $lowIfIndex, $highIfIndex = null) use ($device): ?PortStack {
            if ($highIfIndex === null) {
                Log::debug('Skipping ' . $lowIfIndex . ' due to bad table index from the device');

                return null;
            }
            if ($lowIfIndex == '0' || $highIfIndex == '0') {
                return null;  // we don't care about the default entries for ports that have stacking enabled
            }

            return $this->makePortStack($device, $highIfIndex, $lowIfIndex, $row['IF-MIB::ifStackStatus']);
        })->filter();
    }

    /**
     * @return Collection<int, PortStack>
     */
    private function mapLagMembers(Device $device, SnmpResponse $response): Collection
    {
        return $response->mapTable(function ($row, $memberIfIndex) use ($device): ?PortStack {
            $aggregator = (int) ($row['IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID'] ?? 0);
            if ($aggregator === 0 || $aggregator == $memberIfIndex) {
                return null; // not in a LAG, on some devices a lone port selects itself
            }

            // Store the aggregator on the low side to match ifStackTable,
            // otherwise stackParent()/stackChildren() come out inverted.
            return $this->makePortStack($device, $memberIfIndex, $aggregator, 'active');
        })->filter();
    }

    private function makePortStack(Device $device, int|string $highIfIndex, int|string $lowIfIndex, string $status): PortStack
    {
        return new PortStack([
            'high_ifIndex' => $highIfIndex,
            'high_port_id' => PortCache::getIdFromIfIndex($highIfIndex, $device),
            'low_ifIndex' => $lowIfIndex,
            'low_port_id' => PortCache::getIdFromIfIndex($lowIfIndex, $device),
            'ifStackStatus' => $status,
        ]);
    }

    /**
     * NX-OS reports a dropped member by never mentioning it again. Keep its row as notInService
     * so there is something to alert on, until a discovery finds it still missing.
     *
     * @param  Collection<int, PortStack>  $stored
     * @param  Collection<int, PortStack>  $reported
     * @return Collection<int, PortStack> the reported members and the dropped ones to keep
     */
    private function reconcileMembers(Device $device, Collection $stored, Collection $reported, bool $removeDroppedMembers): Collection
    {
        $reportedByKey = $reported->keyBy->getCompositeKey();
        $dropped = new Collection;

        foreach ($stored as $member) {
            $wasDropped = $member->ifStackStatus === 'notInService';
            $current = $reportedByKey->get($member->getCompositeKey());

            if ($current) {
                if ($wasDropped && $current->ifStackStatus === 'active') {
                    $this->logMember($device, $current, 'rejoined', Severity::Info);
                }
                continue;
            }

            $movedToOtherLag = $reported->contains('high_ifIndex', $member->high_ifIndex);
            if ($movedToOtherLag || ($wasDropped && $removeDroppedMembers)) {
                $this->logMember($device, $member, 'was removed from', Severity::Notice);
                continue;
            }

            if (! $wasDropped) {
                $this->logMember($device, $member, 'dropped out of', Severity::Warning);
            }
            $dropped->push($member->replicate()->fill(['ifStackStatus' => 'notInService']));
        }

        return $reported->merge($dropped);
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
        $device->forgetAttrib(self::LAG_MIB_ATTRIB);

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
