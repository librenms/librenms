<?php

namespace LibreNMS\Ports;

use App\Models\Port;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Util\Mac;
use LibreNMS\Util\StringHelpers;

/**
 * Builds ports and samples from rows keyed by IF-MIB column names, without the MIB prefix.
 * Vendor data joins a row under the IF-MIB name it stands for, or the name of the port attribute it sets.
 */
final class IfMibParser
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
        'ifType', 'ifDuplex', 'ifTrunk', 'ifVlan', 'ifOperStatus', 'ifAdminStatus',
        'pagpOperationMode', 'pagpPortState', 'pagpPartnerDeviceId', 'pagpPartnerLearnMethod', 'pagpPartnerIfIndex',
        'pagpPartnerGroupIfIndex', 'pagpPartnerDeviceName', 'pagpEthcOperationMode', 'pagpDeviceId', 'pagpGroupIfIndex',
    ];

    public const array NAME_COLUMNS = ['ifName', 'ifDescr', 'ifAlias'];

    /**
     * Key the rows of an IF-MIB response by ifIndex and column name.
     *
     * @param  array<array-key, array<string, mixed>>  $values  From SnmpResponse::valuesByIndex()
     * @return array<int, array<string, mixed>>
     */
    public static function fromResponse(array $values): array
    {
        $rows = [];
        foreach ($values as $index => $columns) {
            if (ctype_digit((string) $index)) {
                $row = [];
                foreach ($columns as $oid => $value) {
                    $row[str_starts_with($oid, 'IF-MIB::') ? substr($oid, 8) : $oid] = $value;
                }
                unset($row['ifIndex']);
                $rows[(int) $index] = $row;
            }
        }

        return $rows;
    }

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
     * Fill a port with the discovered attributes of a row. An attribute missing from the row is left out.
     *
     * @param  array<string, mixed>  $row
     */
    public static function toPort(int $ifIndex, array $row): Port
    {
        $attributes = ['ifIndex' => $ifIndex] + array_intersect_key($row, array_flip(self::PORT_ATTRIBUTES));
        foreach (self::NAME_COLUMNS as $field) {
            if (isset($row[$field])) {
                $attributes[$field] = self::cleanName($row[$field]);
            }
        }
        $speed = self::parseSpeed($row);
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

        return new Port($attributes);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function toSample(array $row): PortSample
    {
        $sample = new PortSample;
        foreach (self::NAME_COLUMNS as $field) {
            if (isset($row[$field])) {
                $sample->{$field} = self::cleanName($row[$field]);
            }
        }
        $sample->ifOperStatus = IfOperStatus::tryFromNullable($row['ifOperStatus'] ?? null);
        $sample->ifAdminStatus = IfOperStatus::tryFromNullable($row['ifAdminStatus'] ?? null);
        $sample->ifLastChange = is_numeric($row['ifLastChange'] ?? null) ? (int) $row['ifLastChange'] : null;
        $sample->ifSpeed = self::parseSpeed($row);
        foreach (PortSample::COUNTERS as $field) {
            // Prefer a non-zero 64-bit counter; fall back to 32-bit when missing or stuck at 0 while 32-bit counts.
            $highCapacity = $row[self::HIGH_CAPACITY_COUNTERS[$field] ?? ''] ?? null;
            $value = ctype_digit((string) $highCapacity) && $highCapacity !== '0'
                ? $highCapacity
                : (ctype_digit((string) ($row[$field] ?? '')) ? $row[$field] : $highCapacity);
            if (ctype_digit((string) $value)) {
                $sample->counters[$field] = (string) $value;
            }
        }

        return $sample;
    }

    private static function cleanName(mixed $value): string
    {
        return trim(StringHelpers::inferEncoding((string) $value) ?? '');
    }

    /**
     * The link speed in bits per second, preferring ifHighSpeed. Some devices report garbage in it, beyond a signed integer.
     * A speed of 0 means the device does not know it, so it is null and leaves the stored speed alone.
     *
     * @param  array<string, mixed>  $row
     */
    private static function parseSpeed(array $row): ?int
    {
        $speed = $row['ifSpeed'] ?? null;
        $highSpeed = $row['ifHighSpeed'] ?? null;
        if (is_numeric($highSpeed) && $highSpeed <= 2147483647 && ($highSpeed > 0 || ! $speed)) {
            $speed = (int) $highSpeed * 1000000;
        }

        return is_numeric($speed) && $speed > 0 ? (int) $speed : null;
    }
}
