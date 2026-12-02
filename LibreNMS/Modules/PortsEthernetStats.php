<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Models\Device;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Traits\RequiresPollingMethod;
use SnmpQuery;

/**
 * Ethernet statistics of each port from the EtherLike-MIB dot3StatsTable
 */
class PortsEthernetStats implements Module
{
    use RequiresPollingMethod;

    /**
     * @return string[]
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

    public function shouldDiscover(OS $os): bool
    {
        return false;
    }

    public function discover(OS $os): void
    {
        // no discovery
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        $device = $os->getDevice();
        $stats = SnmpQuery::walk([
            'EtherLike-MIB::dot3StatsAlignmentErrors',
            'EtherLike-MIB::dot3StatsFCSErrors',
            'EtherLike-MIB::dot3StatsSingleCollisionFrames',
            'EtherLike-MIB::dot3StatsMultipleCollisionFrames',
            'EtherLike-MIB::dot3StatsSQETestErrors',
            'EtherLike-MIB::dot3StatsDeferredTransmissions',
            'EtherLike-MIB::dot3StatsLateCollisions',
            'EtherLike-MIB::dot3StatsExcessiveCollisions',
            'EtherLike-MIB::dot3StatsInternalMacTransmitErrors',
            'EtherLike-MIB::dot3StatsCarrierSenseErrors',
            'EtherLike-MIB::dot3StatsFrameTooLongs',
            'EtherLike-MIB::dot3StatsInternalMacReceiveErrors',
            'EtherLike-MIB::dot3StatsSymbolErrors',
        ])->valuesByIndex();

        // the rrd uses short names, other datastores the full counter names
        $rrd_def = RrdDefinition::make()->disableNameChecking()
            ->addDataset('AlignmentErrors', 'COUNTER', null, 100000000000)
            ->addDataset('FCSErrors', 'COUNTER', null, 100000000000)
            ->addDataset('SingleCollisionFrames', 'COUNTER', null, 100000000000)
            ->addDataset('MultipleCollisionFrames', 'COUNTER', null, 100000000000)
            ->addDataset('SQETestErrors', 'COUNTER', null, 100000000000)
            ->addDataset('DeferredTransmissions', 'COUNTER', null, 100000000000)
            ->addDataset('LateCollisions', 'COUNTER', null, 100000000000)
            ->addDataset('ExcessiveCollisions', 'COUNTER', null, 100000000000)
            ->addDataset('InternalMacTransmitErrors', 'COUNTER', null, 100000000000)
            ->addDataset('CarrierSenseErrors', 'COUNTER', null, 100000000000)
            ->addDataset('FrameTooLongs', 'COUNTER', null, 100000000000)
            ->addDataset('InternalMacReceiveErrors', 'COUNTER', null, 100000000000)
            ->addDataset('SymbolErrors', 'COUNTER', null, 100000000000);

        foreach ($stats as $ifIndex => $counters) {
            $port = PortCache::getByIfIndex($ifIndex, $device);
            if ($port === null || $port->deleted || $port->disabled || $port->ifType !== 'ethernetCsmacd') {
                continue;
            }

            $datastore->write('dot3', [
                'dot3StatsAlignmentErrors' => $counters['EtherLike-MIB::dot3StatsAlignmentErrors'] ?? null,
                'dot3StatsFCSErrors' => $counters['EtherLike-MIB::dot3StatsFCSErrors'] ?? null,
                'dot3StatsSingleCollisionFrames' => $counters['EtherLike-MIB::dot3StatsSingleCollisionFrames'] ?? null,
                'dot3StatsMultipleCollisionFrames' => $counters['EtherLike-MIB::dot3StatsMultipleCollisionFrames'] ?? null,
                'dot3StatsSQETestErrors' => $counters['EtherLike-MIB::dot3StatsSQETestErrors'] ?? null,
                'dot3StatsDeferredTransmissions' => $counters['EtherLike-MIB::dot3StatsDeferredTransmissions'] ?? null,
                'dot3StatsLateCollisions' => $counters['EtherLike-MIB::dot3StatsLateCollisions'] ?? null,
                'dot3StatsExcessiveCollisions' => $counters['EtherLike-MIB::dot3StatsExcessiveCollisions'] ?? null,
                'dot3StatsInternalMacTransmitErrors' => $counters['EtherLike-MIB::dot3StatsInternalMacTransmitErrors'] ?? null,
                'dot3StatsCarrierSenseErrors' => $counters['EtherLike-MIB::dot3StatsCarrierSenseErrors'] ?? null,
                'dot3StatsFrameTooLongs' => $counters['EtherLike-MIB::dot3StatsFrameTooLongs'] ?? null,
                'dot3StatsInternalMacReceiveErrors' => $counters['EtherLike-MIB::dot3StatsInternalMacReceiveErrors'] ?? null,
                'dot3StatsSymbolErrors' => $counters['EtherLike-MIB::dot3StatsSymbolErrors'] ?? null,
            ], ['ifName' => (string) $port->ifName], [
                'rrd_name' => RrdNaming::portName($port->port_id, 'dot3'),
                'rrd_oldname' => 'etherlike-' . $ifIndex,
                'rrd_def' => $rrd_def,
            ]);
        }
    }

    public function dataExists(Device $device): bool
    {
        return false; // no database data
    }

    public function cleanup(Device $device): int
    {
        return 0; // no database data
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return null; // no database data
    }
}
