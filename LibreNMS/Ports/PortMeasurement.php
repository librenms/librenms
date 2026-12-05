<?php

namespace LibreNMS\Ports;

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use Brick\Math\BigInteger;
use Illuminate\Support\Arr;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\RRD\PortRrd;
use LibreNMS\RRD\RrdDefinition;

final readonly class PortMeasurement
{
    // The first six counters live on ports, the rest on ports_statistics.
    public const array BASE = ['ifInOctets', 'ifOutOctets', 'ifInErrors', 'ifOutErrors', 'ifInUcastPkts', 'ifOutUcastPkts'];
    public const array COUNTERS = [...self::BASE, 'ifInNUcastPkts', 'ifOutNUcastPkts', 'ifInDiscards', 'ifOutDiscards',
        'ifInUnknownProtos', 'ifInBroadcastPkts', 'ifOutBroadcastPkts', 'ifInMulticastPkts', 'ifOutMulticastPkts'];
    public const array HIGH_CAPACITY_COUNTERS = [
        'ifInOctets' => 'ifHCInOctets',
        'ifInUcastPkts' => 'ifHCInUcastPkts',
        'ifInMulticastPkts' => 'ifHCInMulticastPkts',
        'ifInBroadcastPkts' => 'ifHCInBroadcastPkts',
        'ifOutOctets' => 'ifHCOutOctets',
        'ifOutUcastPkts' => 'ifHCOutUcastPkts',
        'ifOutMulticastPkts' => 'ifHCOutMulticastPkts',
        'ifOutBroadcastPkts' => 'ifHCOutBroadcastPkts',
    ];

    private RrdDefinition $definition;

    public function __construct()
    {
        $this->definition = RrdDefinition::make();
        foreach (self::COUNTERS as $field) {
            $this->definition->addDataset(strtoupper(substr($field, 2)), 'DERIVE', 0, 12500000000);
        }
    }

    /** @param array<string, mixed> $row */
    public static function hasCounters(array $row): bool
    {
        return array_any(self::COUNTERS, fn ($field) => ctype_digit((string) ($row[$field] ?? '')))
            || array_any(self::HIGH_CAPACITY_COUNTERS, fn ($field) => ctype_digit((string) ($row[$field] ?? '')));
    }

    /**
     * The link speed in bps, preferring ifHighSpeed and honoring a configured override.
     *
     * @param  array<string, mixed>  $row
     */
    public static function speed(Device $device, string $ifName, array $row): ?int
    {
        $speed = $row['ifSpeed'] ?? null;
        if (is_numeric($row['ifHighSpeed'] ?? null) && ($row['ifHighSpeed'] > 0 || ! $speed)) {
            $speed = (int) $row['ifHighSpeed'] * 1000000;
        }
        $speed = $device->getAttrib("ifSpeed:$ifName", $speed);

        return is_numeric($speed) ? (int) $speed : null;
    }

    /** @param array<string, mixed> $row */
    public static function updateLink(Device $device, Port $port, array $row): void
    {
        $data = Arr::only($row, ['ifAdminStatus', 'ifOperStatus']);
        if (is_numeric($row['ifLastChange'] ?? null)) {
            $data['ifLastChange'] = $row['ifLastChange'];
        }
        $speed = self::speed($device, $port->ifName ?? '', $row);
        if ($speed !== null) {
            $data['ifSpeed'] = $speed;
        }
        $port->fill($data);
        // The _prev values hold the previous poll, so alert rules see a change for one poll.
        foreach (['ifOperStatus', 'ifAdminStatus', 'ifSpeed'] as $field) {
            if (isset($data[$field])) {
                $port->{$field . '_prev'} = $port->getRawOriginal($field) ?? $data[$field];
            }
        }
        $changes = $port->getDirty();
        if (! $changes) {
            return;
        }
        foreach (array_intersect_key($changes, $data) as $field => $value) {
            Eventlog::log("$field: " . ($port->getRawOriginal($field) ?? 'NULL') . ' -> ' . ($value ?? 'NULL'), $device, 'interface', Severity::Notice, $port->port_id);
        }
        $port->save();
    }

    /**
     * Build the main and extended counter rows from the last committed sample.
     *
     * @param  array<string, mixed>  $row
     * @return array{array<string, float|int|string|null>, array<string, float|int|string|null>}
     */
    public static function sample(Port $port, array $row, int $time): array
    {
        $period = $port->poll_time ? $time - $port->poll_time : null;
        $previous = $port->getRawOriginal() + ($port->statistics?->getRawOriginal() ?? []);
        $base = ['poll_time' => $time, 'poll_prev' => $port->poll_time, 'poll_period' => $period];
        $extended = [];
        foreach (self::COUNTERS as $field) {
            $highCapacityField = self::HIGH_CAPACITY_COUNTERS[$field] ?? null;
            $hc = $highCapacityField === null ? null : ($row[$highCapacityField] ?? null);
            $current = ctype_digit((string) $hc) ? $hc : ($row[$field] ?? null);
            $current = ctype_digit((string) $current) ? $current : null;
            $old = $previous[$field] ?? null;
            $delta = null;
            if ($period > 0 && $old !== null && $current !== null) {
                // Counter64 values can exceed PHP_INT_MAX. A reset starts a new baseline.
                $difference = BigInteger::of($current)->minus((string) $old);
                $delta = $difference->isNegative() ? '0' : (string) $difference;
            }
            $values = [
                $field => $current,
                $field . '_prev' => $old,
                $field . '_delta' => $delta,
                $field . '_rate' => $delta === null ? null : round((float) $delta / $period),
            ];
            if (in_array($field, self::BASE, true)) {
                $base += $values;
            } else {
                $extended += $values;
            }
        }

        return [$base, $extended];
    }

    /**
     * @param  array<string, float|int|string|null>  $counters
     * @param  array<string, mixed>  $row
     */
    public function store(DataStorageInterface $store, Device $device, Port $port, array $counters, array $row): void
    {
        $fields = [];
        foreach (self::COUNTERS as $field) {
            $ds = strtoupper(substr($field, 2));
            $fields[$ds] = $counters[$field];
        }
        foreach (self::BASE as $field) {
            $fields[$field . '_rate'] = $counters[$field . '_rate'];
        }
        foreach (['In', 'Out'] as $direction) {
            $delta = $counters["if{$direction}Octets_delta"];
            $fields["if{$direction}Bits_rate"] = $delta === null ? null : round(8 * $delta / $counters['poll_period']);
        }

        $store->put($device, 'ports', $port->only(['ifName', 'ifAlias', 'ifIndex', 'port_descr_type']) + [
            'rrd_name' => Rrd::portName($port->port_id), 'rrd_def' => $this->definition,
        ], $fields);
        $faster = $port->wasChanged('ifSpeed') && $port->ifSpeed > $port->ifSpeed_prev;
        if ($faster || $port->poll_time === null) { // The first sample created the RRD.
            self::tuneSpeedLimit($device, $port);
        }

        if (isset($row['cie'])) {
            $definition = RrdDefinition::make();
            foreach (array_keys($row['cie']) as $field) {
                $definition->addDataset($field, 'DERIVE', 0);
            }
            $store->put($device, 'drops', [
                'ifName' => $port->ifName, 'rrd_name' => Rrd::portName($port->port_id, 'cie'), 'rrd_def' => $definition,
            ], $row['cie']);
        }
    }

    /** Cap the port RRD at the link speed to drop counter spikes. */
    public static function tuneSpeedLimit(Device $device, Port $port): void
    {
        $setting = $device->getAttrib('ifName_tune:' . $port->ifName)
            ?? $device->getAttrib('override_rrdtool_tune') ?? LibrenmsConfig::get('rrdtool_tune');
        if (filter_var($setting, FILTER_VALIDATE_BOOL)) {
            Rrd::tune(Rrd::name($device->hostname, Rrd::portName($port->port_id)), PortRrd::tuneLimits((int) $port->ifSpeed));
        }
    }
}
