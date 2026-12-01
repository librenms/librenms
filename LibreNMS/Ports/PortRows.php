<?php

namespace LibreNMS\Ports;

use App\Models\Port;

final class PortRows
{
    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @param  list<Port>  $ports
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    public static function forKnownPorts(array $rows, array $ports): array
    {
        $knownIndexes = array_fill_keys(array_column($ports, 'ifIndex'), true);

        return array_values(array_filter(
            $rows,
            fn ($row) => isset($knownIndexes[$row['ifIndex']]),
        ));
    }

    /**
     * Map available vendor columns to port fields, retaining genuine zeroes.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $columns
     * @return array<string, mixed>
     */
    public static function mapFields(array $row, array $columns): array
    {
        $fields = [];
        foreach ($columns as $field => $column) {
            if (isset($row[$column])) {
                $fields[$field] = $row[$column];
            }
        }

        return $fields;
    }
}
