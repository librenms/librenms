<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Mempool;
use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\OS;
use LibreNMS\Util\IP;
use LibreNMS\Util\Oid;
use SnmpQuery;

class SonusSbc extends OS
{
    /**
     * SBC 1000 and 2000 do not implement the Sonus MIBs, only HOST-RESOURCES-MIB
     *
     * @return Collection<int, Mempool>
     */
    public function discoverMempools(): Collection
    {
        $mempools = $this->discoverYamlMempools()->each(function (Mempool $mempool): void {
            // node names can be longer than mempool_index
            $mempool->mempool_index = (string) crc32($mempool->mempool_index);
        });

        return $mempools->isNotEmpty() ? $mempools : $this->discoverHrMempools();
    }

    /**
     * The address of the peer is only in the index, yaml can not decode it
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ntpPeers', SensorType::State)]
    protected function discoverNtpPeerSensors(): Collection
    {
        $sensors = new Collection;
        $peers = SnmpQuery::numericIndex()->walk('SONUS-GEN2-NTP-SERVICES-MIB::sonusNtpPeerStatusState')
            ->throwIfConnectionError()
            ->pluck('SONUS-GEN2-NTP-SERVICES-MIB::sonusNtpPeerStatusState');

        foreach ($peers as $index => $state) {
            $ceName = Oid::stringFromOid($index);
            $peer = IP::fromSnmpString(implode('.', array_slice(explode('.', $index), strlen($ceName) + 2)), true);

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => ".1.3.6.1.4.1.2879.2.8.7.1.3.1.3.$index",
                'sensor_index' => "ntp.$ceName.$peer",
                'sensor_type' => 'sonusNtpPeerState',
                'sensor_descr' => "$ceName NTP peer $peer",
                'sensor_current' => $state,
            ])->withStates([
                StateTranslation::define('outofsync', 1, Severity::Error),
                StateTranslation::define('insync', 2, Severity::Ok),
                StateTranslation::define('reachable', 3, Severity::Warning),
            ]));
        }

        return $sensors;
    }
}
