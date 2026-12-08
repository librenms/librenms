<?php

namespace App\Graphs\Influxdb;

use InfluxDB2\FluxRecord;
use InfluxDB2\FluxTable;

/**
 * Reads the result tables of Flux queries into the points of each queried series.
 * Each query reads one field of one series, so its tables hold the points of that series.
 */
class InfluxCsvTable
{
    /**
     * @param  list<FluxTable>  $tables
     */
    public function __construct(private readonly array $tables)
    {
    }

    /**
     * The points of the table, by the unix time each point's interval ends
     *
     * @return array<int, float>
     */
    public function series(): array
    {
        $points = [];
        $table = $this->tables[0] ?? null;

        foreach ($table?->records ?? [] as $record) {
            $time = self::timestamp($record);
            $value = self::value($record);
            if ($time === null || $value === null || is_bool($value)) {
                continue;
            }

            $points[$time] = (float) $value;
        }

        return $points;
    }

    /**
     * The value of a record. The queries pivot the _field column, so the value is under the field name
     * (usage, INOCTETS, ...) instead of _value.
     */
    private static function value(FluxRecord $record): mixed
    {
        if (isset($record->values['_value'])) {
            return $record->values['_value'];
        }

        foreach ($record->values as $column => $value) {
            if (! str_starts_with((string) $column, '_') && ! is_array($value) && ($value === null || is_int($value) || is_float($value) || is_string($value) || is_bool($value))) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The sorted unix times of all points of the tables, they line up the series of the graph
     *
     * @return list<int>
     */
    public function timestamps(): array
    {
        $times = [];
        foreach ($this->tables as $table) {
            foreach ($table->records as $record) {
                $time = self::timestamp($record);
                if ($time !== null) {
                    $times[$time] = true;
                }
            }
        }
        ksort($times);

        return array_map('intval', array_keys($times));
    }

    /**
     * The unix time of a record, null when it has no _time column
     */
    private static function timestamp(FluxRecord $record): ?int
    {
        $time = $record['_time'] ?? null;

        if ($time instanceof \DateTimeInterface) {
            return $time->getTimestamp();
        }

        if (is_string($time) && $time !== '') {
            $parsed = strtotime($time);

            return $parsed === false ? null : $parsed;
        }

        return null;
    }
}