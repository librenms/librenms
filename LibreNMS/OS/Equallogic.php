<?php

namespace LibreNMS\OS;

use App\Models\Sensor;
use App\Models\Storage;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use SnmpQuery;

class Equallogic extends OS
{
    public function discoverStorage(): Collection
    {
        return SnmpQuery::mibDir('equallogic')->walk([
            'EQLVOLUME-MIB::eqliscsiVolumeTable',
            'EQLVOLUME-MIB::eqliscsiVolumeStatusTable',
        ])->mapTable(fn ($data, $eqliscsiLocalMemberId, $eqliscsiVolumeIndex): Storage => new Storage([
            'type' => 'equallogic',
            'storage_type' => $data['EQLVOLUME-MIB::eqliscsiVolumeAdminStatus'] ?? null,
            'storage_descr' => $data['EQLVOLUME-MIB::eqliscsiVolumeName'] ?? "volume $eqliscsiVolumeIndex",
            'storage_index' => "$eqliscsiLocalMemberId.$eqliscsiVolumeIndex",
            'storage_units' => 1000000,
            'storage_used_oid' => ".1.3.6.1.4.1.12740.5.1.7.7.1.13.$eqliscsiLocalMemberId.$eqliscsiVolumeIndex",
        ])->fillUsage($data['EQLVOLUME-MIB::eqliscsiVolumeStatusAllocatedSpace'] ?? null, $data['EQLVOLUME-MIB::eqliscsiVolumeSize'] ?? null));
    }

    /**
     * The group returns the components of all members, so the sensor index needs the member when there is more than one.
     * Sensors that were discovered without it keep their index, else their history is lost.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('member-components', SensorType::Fanspeed, SensorType::State, SensorType::Temperature)]
    protected function discoverMemberComponentSensors(): Collection
    {
        $sensors = new Collection;
        $memberNames = SnmpQuery::walk('EQLMEMBER-MIB::eqlMemberName')->throwIfConnectionError()->pluck();
        $components = SnmpQuery::numericIndex()->walk([
            'EQLMEMBER-MIB::eqlMemberHealthDetailsTemperatureTable',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanTable',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsPowerSupplyTable',
            'EQLDISK-MIB::eqlDiskStatus',
            'EQLDISK-MIB::eqlDiskSerialNumber',
        ])->throwIfConnectionError()->valuesByIndex();

        $indexes = $this->getDevice()->sensors()->pluck('sensor_index', 'sensor_oid');
        $singleMember = collect($components)->keys()->unique(fn (string $oidIndex): string => explode('.', $oidIndex)[1])->count() === 1;

        foreach ($components as $oidIndex => $row) {
            [$group, $member, $id] = explode('.', (string) $oidIndex);
            $descrPrefix = isset($memberNames["$group.$member"]) ? $memberNames["$group.$member"] . ' - ' : '';
            $sensorIndex = fn (string $oid, string|int $singleMemberIndex): string|int => $indexes[$oid]
                ?? ($singleMember ? $singleMemberIndex : "$member.$id");

            foreach (['Temperature' => [SensorType::Temperature, 6], 'Fan' => [SensorType::Fanspeed, 7]] as $kind => [$type, $table]) {
                $column = "EQLMEMBER-MIB::eqlMemberHealthDetails$kind";

                if (empty($row["{$column}CurrentState"])) {
                    continue; // unknown, the slot is not used
                }

                $oid = ".1.3.6.1.4.1.12740.2.1.$table.1.3.$oidIndex";
                $sensors->push(new Sensor([
                    'sensor_class' => $type->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => $sensorIndex($oid, 100 + (int) $id),
                    'sensor_type' => 'snmp',
                    'sensor_descr' => $descrPrefix . $row["{$column}Name"],
                    'sensor_limit_low' => $row["{$column}LowCriticalThreshold"] ?? null,
                    'sensor_limit_low_warn' => $row["{$column}LowWarningThreshold"] ?? null,
                    'sensor_limit_warn' => $row["{$column}HighWarningThreshold"] ?? null,
                    'sensor_limit' => $row["{$column}HighCriticalThreshold"] ?? null,
                    'sensor_current' => $row["{$column}Value"] ?? null,
                ]));
            }

            if (isset($row['EQLMEMBER-MIB::eqlMemberHealthDetailsPowerSupplyCurrentState'])) {
                $oid = ".1.3.6.1.4.1.12740.2.1.8.1.3.$oidIndex";
                $sensors->push(new Sensor([
                    'sensor_class' => 'state',
                    'sensor_oid' => $oid,
                    'sensor_index' => $sensorIndex($oid, 100 + (int) $id),
                    'sensor_type' => 'eqlMemberPowerSupplyCurrentState',
                    'sensor_descr' => $descrPrefix . ($row['EQLMEMBER-MIB::eqlMemberHealthDetailsPowerSupplyName'] ?? "Power Supply $id"),
                    'sensor_current' => $row['EQLMEMBER-MIB::eqlMemberHealthDetailsPowerSupplyCurrentState'],
                ])->withStates([
                    ['value' => 1, 'generic' => 0, 'descr' => 'on-and-operating'],
                    ['value' => 2, 'generic' => 1, 'descr' => 'no-ac-power'],
                    ['value' => 3, 'generic' => 2, 'descr' => 'failed-or-no-data'],
                ]));
            }

            if (isset($row['EQLDISK-MIB::eqlDiskStatus'])) {
                $oid = ".1.3.6.1.4.1.12740.3.1.1.1.8.$oidIndex";
                $sensors->push(new Sensor([
                    'sensor_class' => 'state',
                    'sensor_oid' => $oid,
                    'sensor_index' => $sensorIndex($oid, "eqlDiskStatus.$id"),
                    'sensor_type' => 'eqlDiskStatus',
                    'sensor_descr' => "{$descrPrefix}Disk $id - " . trim((string) ($row['EQLDISK-MIB::eqlDiskSerialNumber'] ?? '')),
                    'sensor_current' => $row['EQLDISK-MIB::eqlDiskStatus'],
                ])->withStates([
                    ['value' => 1, 'generic' => 0, 'descr' => 'on-line'],
                    ['value' => 2, 'generic' => 0, 'descr' => 'spare'],
                    ['value' => 3, 'generic' => 2, 'descr' => 'failed'],
                    ['value' => 4, 'generic' => 1, 'descr' => 'off-line'],
                    ['value' => 5, 'generic' => 1, 'descr' => 'alt-sig'],
                    ['value' => 6, 'generic' => 2, 'descr' => 'too-small'],
                    ['value' => 7, 'generic' => 0, 'descr' => 'history-of-failures'],
                    ['value' => 8, 'generic' => 1, 'descr' => 'unsupported-version'],
                    ['value' => 9, 'generic' => 1, 'descr' => 'unhealthy'],
                    ['value' => 10, 'generic' => 1, 'descr' => 'replacement'],
                    ['value' => 11, 'generic' => 2, 'descr' => 'encrypted'],
                    ['value' => 12, 'generic' => 1, 'descr' => 'notApproved'],
                    ['value' => 13, 'generic' => 2, 'descr' => 'preempt-failed'],
                ]));
            }
        }

        return $sensors;
    }
}
