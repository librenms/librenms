<?php

/**
 * Core.php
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
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Events\OsChangedEvent;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Eventlog;
use App\Observers\DeviceObserver;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Icmp\FpingResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\DeviceTypeDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\Compare;
use LibreNMS\Util\Number;
use LibreNMS\Util\Time;
use Log;
use SnmpQuery;

class Core implements Module
{
    /**
     * @inheritDoc
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * ICMP alone is enough to poll uptime and availability.
     *
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp, PollingMethodType::Icmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return $os->getMethodResults()->isAvailable(PollingMethodType::Snmp);
    }

    public function discover(OS $os): void
    {
        $response = SnmpQuery::numeric()->get([
            'SNMPv2-MIB::sysObjectID.0',
            'SNMPv2-MIB::sysDescr.0',
            'SNMPv2-MIB::sysName.0',
        ]);

        if ($response->hasConnectionError()) {
            // device stopped answering after shouldDiscover(), keep what we have like poll() does
            Log::warning('Core discovery: SNMP connection error, keeping os ' . $os->getDevice()->os);

            return;
        }

        $snmpdata = $response->values();

        $snmp_engine = SnmpQuery::get('SNMP-FRAMEWORK-MIB::snmpEngineID.0')->value();

        $device = $os->getDevice();
        $device->fill([
            'sysObjectID' => $snmpdata['.1.3.6.1.2.1.1.2.0'] ?? null,
            'sysName' => $snmpdata['.1.3.6.1.2.1.1.5.0'] ?? null,
            'sysDescr' => $snmpdata['.1.3.6.1.2.1.1.1.0'] ?? null,
            'snmpEngineID' => $snmp_engine,
        ]);

        foreach (['sysObjectID', 'sysName', 'sysDescr', 'snmpEngineID'] as $attribute) {
            if ($device->isDirty($attribute)) {
                Log::debug(DeviceObserver::attributeChangedMessage($attribute, $device->$attribute, $device->getOriginal($attribute)));
                $os->getDeviceArray()[$attribute] = $device->$attribute; // update device array
            }
        }

        // detect OS
        $device->os = self::detectOS($device, false);

        // Set type to a predefined type for the OS if it's not user set (still could be overridden later by os discovery)
        if (! $device->getAttrib('override_device_type')) {
            $device->type = LibrenmsConfig::getOsSetting($device->os, 'type');
            // $os is still the previous OS when detection has just changed it
            $device_array = ['os' => $device->os] + $os->getDeviceArray();
            $detected = $device->isDirty('os') ? OS::make($device_array) : $os;
            if ($detected instanceof DeviceTypeDiscovery) {
                $device->type = $detected->discoverDeviceType() ?? $device->type;
            }
            $os->getDeviceArray()['type'] = $device->type;
        }

        if ($device->isDirty('os')) {
            OsChangedEvent::dispatch($device);
        }
    }

    public function shouldPoll(OS $os): bool
    {
        return $os->getMethodResults()->isAvailable(PollingMethodType::Snmp) || $os->getDevice()->polling()->isEnabled(PollingMethodType::Icmp);
    }

    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        $this->storeIcmpResponse($os);

        if (! $os->getMethodResults()->isAvailable(PollingMethodType::Snmp)) {
            return;
        }

        $device = $os->getDevice();
        $oids = [];

        // fill required fields if they are empty
        if (! isset($device->sysDescr)) {
            $oids[] = 'SNMPv2-MIB::sysDescr.0';
        }
        if (! isset($device->sysObjectID)) {
            $oids[] = 'SNMPv2-MIB::sysObjectID.0';
        }
        $oids[] = 'SNMPv2-MIB::sysUpTime.0'; // always poll uptime

        $snmpdata = SnmpQuery::numeric()->get($oids)->values();

        $device->fill([
            'sysDescr' => $snmpdata['.1.3.6.1.2.1.1.1.0'] ?? $device->sysDescr,
            'sysObjectID' => $snmpdata['.1.3.6.1.2.1.1.2.0'] ?? $device->sysObjectID,
        ]);

        $this->calculateUptime($os, $snmpdata['.1.3.6.1.2.1.1.3.0'] ?? null, $datastore);
        $device->save();
    }

    public function dataExists(Device $device): bool
    {
        return false; // no module specific data
    }

    public function cleanup(Device $device): int
    {
        return 0; // nothing to cleanup
    }

    /**
     * @inheritDoc
     */
    public function dump(Device $device, string $type): ?array
    {
        return null; // all data here is stored in the devices table and covered by the os module
    }

    /**
     * Detect the os of the given device.
     *
     * @param  Device  $device  device to check
     * @param  bool  $fetch  fetch sysDescr and sysObjectID fresh from the device
     * @return string the name of the os
     *
     * @throws \Exception
     */
    public static function detectOS(Device $device, bool $fetch = true): string
    {
        if ($fetch) {
            // some devices act oddly when getting both OIDs at once
            $device->sysDescr = SnmpQuery::device($device)->get('SNMPv2-MIB::sysDescr.0')->value();
            $device->sysObjectID = SnmpQuery::device($device)->numeric()->get('SNMPv2-MIB::sysObjectID.0')->value();
        }

        Log::debug("| $device->sysDescr | $device->sysObjectID | \n");

        $sysDescr = (string) ($device->sysDescr ?? '');
        $sysObjectID = (string) ($device->sysObjectID ?? '');

        $deferred_os = [];
        $generic_os = [
            'airos' => true,
            'freebsd' => true,
            'linux' => true,
        ];

        // check yaml files
        $os_defs = LibrenmsConfig::get('os');

        foreach ($os_defs as $os => $def) {
            if (isset($def['discovery']) && ! isset($generic_os[$os])) {
                if (self::discoveryIsSlow($def)) {
                    // defer all os that use snmpget or snmpwalk
                    $deferred_os[] = $os;
                    continue;
                }

                foreach ($def['discovery'] as $item) {
                    if (self::checkDiscovery($device, $item, $def['mib_dir'] ?? null, $sysDescr, $sysObjectID)) {
                        return $os;
                    }
                }
            }
        }

        // check deferred os
        foreach ($deferred_os as $os) {
            foreach ($os_defs[$os]['discovery'] as $item) {
                if (self::checkDiscovery($device, $item, $os_defs[$os]['mib_dir'] ?? null, $sysDescr, $sysObjectID)) {
                    return $os;
                }
            }
        }

        // check generic os
        foreach (['airos', 'freebsd', 'linux'] as $os) {
            if (isset($os_defs[$os]['discovery'])) {
                foreach ($os_defs[$os]['discovery'] as $item) {
                    if (self::checkDiscovery($device, $item, $os_defs[$os]['mib_dir'] ?? null, $sysDescr, $sysObjectID)) {
                        return $os;
                    }
                }
            }
        }

        return 'generic';
    }

    /**
     * Check an array of conditions if all match, return true
     * sysObjectID if sysObjectID starts with any of the values under this item
     * sysDescr if sysDescr contains any of the values under this item
     * sysDescr_regex if sysDescr matches any of the regexes under this item
     * snmpget perform an snmpget on `oid` and check if the result contains `value`. Other subkeys: options, mib_dir
     *
     * Appending _except to any condition will invert the match.
     *
     * @param  array  $array  Array of items, keys should be sysObjectID, sysDescr, or sysDescr_regex
     * @param  string|array  $mibdir  MIB directory for evaluated OS
     * @return bool the result (all items passed return true)
     */
    protected static function checkDiscovery(Device $device, array $array, $mibdir, string $sysDescr = '', string $sysObjectID = ''): bool
    {
        if ($sysDescr === '' && $sysObjectID === '') {
            $sysDescr = (string) ($device->sysDescr ?? '');
            $sysObjectID = (string) ($device->sysObjectID ?? '');
        }

        // all items must be true
        foreach ($array as $key => $value) {
            $check = str_ends_with((string) $key, '_except');
            if ($check) {
                $key = substr((string) $key, 0, -7);
            }

            if ($key === 'sysObjectID') {
                $matched = false;
                if (is_array($value)) {
                    foreach ($value as $v) {
                        if ($v !== '' && str_starts_with($sysObjectID, (string) $v)) {
                            $matched = true;
                            break;
                        }
                    }
                } else {
                    $matched = $value !== '' && str_starts_with($sysObjectID, (string) $value);
                }
                if ($matched === $check) {
                    return false;
                }
            } elseif ($key === 'sysDescr') {
                $matched = false;
                if (is_array($value)) {
                    foreach ($value as $v) {
                        if ($v !== '' && str_contains($sysDescr, (string) $v)) {
                            $matched = true;
                            break;
                        }
                    }
                } else {
                    $matched = $value !== '' && str_contains($sysDescr, (string) $value);
                }
                if ($matched === $check) {
                    return false;
                }
            } elseif ($key === 'sysDescr_regex') {
                if (Str::isMatch($value, $sysDescr) === $check) {
                    return false;
                }
            } elseif ($key === 'sysObjectID_regex') {
                if (Str::isMatch($value, $sysObjectID) === $check) {
                    return false;
                }
            } elseif ($key === 'snmpget') {
                $response = SnmpQuery::device($device)
                    ->options($value['options'] ?? null)
                    ->mibDir($value['mib_dir'] ?? $mibdir)
                    ->get($value['oid']);

                if (Compare::values($response->isValid() ? $response->value() : null, $value['value'], $value['op'] ?? 'contains') === $check) {
                    return false;
                }
            } elseif ($key === 'snmpwalk') {
                $walk_values = SnmpQuery::device($device)
                    ->options($value['options'] ?? null)
                    ->mibDir($value['mib_dir'] ?? $mibdir)
                    ->walk($value['oid'])
                    ->values();
                $op = $value['op'] ?? 'contains';
                $expected = $value['value'];
                $matched = false;
                foreach ($walk_values as $val) {
                    if (Compare::values($val, $expected, $op)) {
                        $matched = true;
                        break;
                    }
                }
                if ($matched === $check) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Store the ping response of the ICMP check in the device stats and icmp-perf rrd
     */
    private function storeIcmpResponse(OS $os): void
    {
        $result = $os->getMethodResults()->result(PollingMethodType::Icmp);
        if (! $result instanceof \LibreNMS\Polling\Method\ProbeResult) {
            return;
        }

        $device = $os->getDevice();

        if ($result->stat('duplicates')) {
            Eventlog::log('Duplicate ICMP response detected! This could indicate a network issue.', $device, 'icmp', Severity::Warning);
        }

        $response = $result->stat('fping_status');
        if ($response instanceof FpingResponse) {
            $response->saveStats($device);
        }
    }

    private function calculateUptime(OS $os, ?string $sysUpTime, DataStorageInterface $datastore): void
    {
        $device = $os->getDevice();

        if (LibrenmsConfig::get("os.$device->os.bad_uptime")) {
            return;
        }

        $uptime_data = SnmpQuery::make()->get(['SNMP-FRAMEWORK-MIB::snmpEngineTime.0', 'HOST-RESOURCES-MIB::hrSystemUptime.0'])->values();

        $uptime = max(
            round(Number::cast($sysUpTime) / 100),
            LibrenmsConfig::get("os.$device->os.bad_snmpEngineTime") ? 0 : Number::cast($uptime_data['SNMP-FRAMEWORK-MIB::snmpEngineTime.0'] ?? 0),
            LibrenmsConfig::get("os.$device->os.bad_hrSystemUptime") ? 0 : round(Number::cast($uptime_data['HOST-RESOURCES-MIB::hrSystemUptime.0'] ?? 0) / 100)
        );
        Log::debug("Uptime seconds: $uptime\n");

        // set it if unless it is wrong
        if ($uptime > 0) {
            if ($uptime < $device->uptime) {
                Eventlog::log('Device rebooted after ' . Time::formatInterval($device->uptime) . " -> {$uptime}s", $device, 'reboot', Severity::Warning, $device->uptime);
                if (LibrenmsConfig::get('discovery_on_reboot')) {
                    $device->last_discovered = null;
                    $device->save();
                }
            }

            $datastore->put($os->getDeviceArray(), 'uptime', [
                'rrd_def' => RrdDefinition::make()->addDataset('uptime', 'GAUGE', 0),
            ], $uptime);

            $os->enableGraph('uptime');

            Log::info('Uptime: ' . Time::formatInterval($uptime));
            $device->uptime = $uptime;
        }
    }

    /**
     * @param  array<string, mixed>  $def
     */
    protected static function discoveryIsSlow(array $def): bool
    {
        foreach ($def['discovery'] as $item) {
            if (array_key_exists('snmpget', $item) || array_key_exists('snmpwalk', $item)) {
                return true;
            }
        }

        return false;
    }
}
