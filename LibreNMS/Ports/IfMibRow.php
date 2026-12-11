<?php

namespace LibreNMS\Ports;

use App\Models\Port;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Util\Mac;

/**
 * Builds ports and samples from rows keyed by IF-MIB column names, without the MIB prefix.
 * Vendor data joins a row under the IF-MIB name it stands for, or the name of the port attribute it sets.
 */
final class IfMibRow
{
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

    /** Discovered attributes stored as reported */
    private const array PORT_ATTRIBUTES = [
        'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifDuplex', 'ifTrunk', 'ifVlan', 'ifOperStatus', 'ifAdminStatus',
        'pagpOperationMode', 'pagpPortState', 'pagpPartnerDeviceId', 'pagpPartnerLearnMethod', 'pagpPartnerIfIndex',
        'pagpPartnerGroupIfIndex', 'pagpPartnerDeviceName', 'pagpEthcOperationMode', 'pagpDeviceId', 'pagpGroupIfIndex',
    ];

    private const array IDENTITY = ['ifName', 'ifDescr', 'ifAlias'];

    private const array STATUSES = ['ifOperStatus', 'ifAdminStatus'];

    /**
     * Map the available vendor columns to row fields, retaining genuine zeroes.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $columns  Row fields and the vendor column that holds each
     * @return array<string, mixed>
     */
    public static function map(array $values, array $columns): array
    {
        $row = [];
        foreach ($columns as $field => $column) {
            if (isset($values[$column])) {
                $row[$field] = $values[$column];
            }
        }

        return $row;
    }

    /**
     * Fill a port with the discovered attributes of a row. An attribute missing from the row keeps its stored value.
     *
     * @param  array<string, mixed>  $row
     */
    public static function port(int $ifIndex, array $row, ?Port $port = null): Port
    {
        $attributes = ['ifIndex' => $ifIndex] + array_intersect_key($row, array_flip(self::PORT_ATTRIBUTES));
        $speed = self::speed($row);
        if ($speed !== null) {
            $attributes['ifSpeed'] = $speed;
        }
        if (is_numeric($row['ifMtu'] ?? null)) {
            $attributes['ifMtu'] = (int) $row['ifMtu'];
        }
        if (isset($row['ifPhysAddress'])) {
            $attributes['ifPhysAddress'] = Mac::parseSnmp($row['ifPhysAddress'])->hex();
        }
        if (array_key_exists('ifConnectorPresent', $row)) {
            $attributes['ifConnectorPresent'] = in_array($row['ifConnectorPresent'], ['true', 'false'], true) ? $row['ifConnectorPresent'] : null;
        }

        return ($port ?? new Port)->fill($attributes);
    }

    /**
     * Fill a sample with the measurements of a row. A measurement missing from the row keeps its value.
     *
     * @param  array<string, mixed>  $row
     */
    public static function sample(array $row, ?PortSample $sample = null): PortSample
    {
        $sample ??= new PortSample;
        foreach (self::IDENTITY as $field) {
            if (isset($row[$field])) {
                $sample->$field = (string) $row[$field];
            }
        }
        foreach (self::STATUSES as $field) {
            if (isset($row[$field])) {
                $sample->$field = IfOperStatus::tryFromNullable($row[$field]);
            }
        }
        if (is_numeric($row['ifLastChange'] ?? null)) {
            $sample->ifLastChange = (int) $row['ifLastChange'];
        }
        $sample->ifSpeed = self::speed($row) ?? $sample->ifSpeed;
        foreach (PortSample::COUNTERS as $field) {
            // Prefer the 64-bit column, the device may implement it on only some interfaces.
            $highCapacity = isset(self::HIGH_CAPACITY_COUNTERS[$field]) ? ($row[self::HIGH_CAPACITY_COUNTERS[$field]] ?? null) : null;
            $value = ctype_digit((string) $highCapacity) ? $highCapacity : ($row[$field] ?? null);
            if (ctype_digit((string) $value)) {
                $sample->$field = $value;
            }
        }

        return $sample;
    }

    /**
     * The link speed in bits per second, preferring ifHighSpeed.
     *
     * @param  array<string, mixed>  $row
     */
    private static function speed(array $row): ?int
    {
        $speed = $row['ifSpeed'] ?? null;
        $highSpeed = $row['ifHighSpeed'] ?? null;
        if (is_numeric($highSpeed) && ($highSpeed > 0 || ! $speed)) {
            return (int) $highSpeed * 1000000;
        }

        return is_numeric($speed) ? (int) $speed : null;
    }
}
