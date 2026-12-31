<?php

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\EntPhysical;
use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Eurostor extends OS implements OSDiscovery
{
    public function discoverOS(Device $device): void
    {
        $info = SnmpQuery::get([
            'proware-SNMP-MIB::siVendor.0',
            'proware-SNMP-MIB::siModel.0',
            'proware-SNMP-MIB::siSerial.0',
            'proware-SNMP-MIB::siFirmVer.0',
        ])->values();

        $device->version = $info['proware-SNMP-MIB::siFirmVer.0'] ?? null;
        $device->hardware = $info['proware-SNMP-MIB::siModel.0'] ?? null;
        $device->features = $info['proware-SNMP-MIB::siVendor.0'] ?? null;
        $device->serial = $info['proware-SNMP-MIB::siSerial.0'] ?? null;

        if (preg_match('/^ES/', (string) $device->hardware)) {
            $device->hardware = 'EUROstore [' . $device->hardware . ']';
        }

        if (preg_match('/^ARC/', (string) $device->features)) {
            $device->features = 'Controller: Areca ' . $device->features;
        }

        // Sometimes firmware outputs serial as hex-string
        if ($device->serial) {
            $device->serial = StringHelpers::decodeSnmpHexText($device->serial);
        }
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = new Collection;
        $id = 1;

        $chassis_array = SnmpQuery::hideMib()->walk('proware-SNMP-MIB::systeminformation')->table(1);
        foreach ($chassis_array as $chassis_contents) {
            // Discover the chassis
            $inventory->push(new EntPhysical([
                'entPhysicalIndex' => $id++,
                'entPhysicalDescr' => "Eurostore {$chassis_contents['siModel']}",
                'entPhysicalClass' => 'chassis',
                'entPhysicalModelName' => $chassis_contents['siModel'],
                'entPhysicalSerialNum' => $chassis_contents['siSerial'],
                'entPhysicalContainedIn' => '0',
                'entPhysicalVendorType' => $chassis_contents['siVendor'],
                'entPhysicalHardwareRev' => $chassis_contents['siBootVer'],
                'entPhysicalFirmwareRev' => $chassis_contents['siFirmVer'],
            ]));
        }

        for ($i = 1; $i <= 8; $i++) {
            $backplane_array = SnmpQuery::hideMib()->walk('proware-SNMP-MIB::hwEnclosure' . $i)->table(1);

            foreach ($backplane_array as $backplane_contents) {
                if (empty($backplane_contents['hwEnclosure0' . $i . 'Installed']) || $backplane_contents['hwEnclosure0' . $i . 'Installed'] != 2) {
                    continue;
                }
                $backplane_id = $id++;
                // Discover the chassis
                $inventory->push(new EntPhysical([
                    'entPhysicalIndex' => $backplane_id,
                    'entPhysicalDescr' => $backplane_contents['hwEnclosure0' . $i . 'Description'],
                    'entPhysicalClass' => 'backplane',
                    'entPhysicalContainedIn' => '1',
                    'entPhysicalParentRelPos' => $i,
                ]));

                $hdd_array = SnmpQuery::hideMib()->walk('proware-SNMP-MIB::hddEnclosure0' . $i . 'InfoTable')->table(1);
                foreach ($hdd_array as $hdd_contents) {
                    // Discover the chassis
                    $inventory->push(new EntPhysical([
                        'entPhysicalContainedIn' => $backplane_id,
                        'entPhysicalIndex' => $id++,
                        'entPhysicalDescr' => $hdd_contents['hddEnclosure0' . $i . 'Desc'],
                        'entPhysicalClass' => 'container',
                        'entPhysicalParentRelPos' => $hdd_contents['hddEnclosure0' . $i . 'Slots'],
                        'entPhysicalName' => $hdd_contents['hddEnclosure0' . $i . 'Name'],
                        'entPhysicalSerialNum' => $hdd_contents['hddEnclosure0' . $i . 'Serial'],
                        'entPhysicalFirmwareRev' => $hdd_contents['hddEnclosure0' . $i . 'FirmVer'],
                        'entPhysicalIsFRU' => 'true',
                        'entPhysicalAlias' => $hdd_contents['hddEnclosure0' . $i . 'State'],
                    ]));
                }
            }
        }

        return $inventory;
    }

    /**
     * The disks of up to 8 enclosures, grouped by the raid set they are a member of
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('disks', SensorType::State)]
    protected function discoverDiskSensors(): Collection
    {
        $sensors = new Collection;
        $raidSets = [];

        foreach (SnmpQuery::walk('proware-SNMP-MIB::raidInfoTable')->table(1) as $raid) {
            // enclosure and slot of the disks, like E1S1,E1S2,E2S1
            foreach (explode(',', $raid['proware-SNMP-MIB::raidMemberDiskChannels'] ?? '') as $channel) {
                $raidSets[$channel] ??= $raid['proware-SNMP-MIB::raidName'] ?? null;
            }
        }

        for ($i = 1; $i <= 8; $i++) {
            foreach (SnmpQuery::walk("proware-SNMP-MIB::hddEnclosure0{$i}InfoTable")->throwIfConnectionError()->table(1) as $slot => $disk) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => ".1.3.6.1.4.1.14752.1.3.3.$i.4.1.8.$slot",
                    'sensor_index' => "hddEnclosure0$i$slot",
                    'sensor_type' => 'raidMember',
                    'sensor_descr' => $disk["proware-SNMP-MIB::hddEnclosure0{$i}Desc"] ?? '',
                    'sensor_current' => $this->diskState($disk["proware-SNMP-MIB::hddEnclosure0{$i}State"] ?? ''),
                    'entPhysicalIndex' => "hddEnclosure0$i$slot",
                    'group' => $raidSets["E{$i}S$slot"] ?? 'Non RAID member',
                ])->withStates([
                    StateTranslation::define('undefined', 0, Severity::Warning),
                    StateTranslation::define('member', 1, Severity::Ok),
                    StateTranslation::define('spare', 2, Severity::Unknown),
                    StateTranslation::define('failed', 3, Severity::Error),
                ]));
            }
        }

        return $sensors;
    }

    /**
     * Disk states are polled as strings
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors->where('sensor_type', 'raidMember') as $sensor) {
            if (isset($values[$sensor->sensor_id])) {
                $values[$sensor->sensor_id] = $this->diskState($values[$sensor->sensor_id]);
            }
        }

        return $values;
    }

    private function diskState(string $state): int
    {
        return ['RaidSet Member' => 1, 'Hot Spare' => 2, 'Failed' => 3][$state] ?? 0;
    }
}
