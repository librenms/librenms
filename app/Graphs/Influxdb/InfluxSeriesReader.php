<?php

namespace App\Graphs\Influxdb;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\Formula;
use App\Data\Graphing\SeriesReaderInterface;
use App\Data\Graphing\SeriesSum;
use App\Data\TimeSeries\LegacyMetric;
use App\Data\TimeSeries\MetricIdentity;
use App\Data\TimeSeries\SeriesData;
use App\Facades\LibrenmsConfig;
use LibreNMS\Data\Store\InfluxDBv2;
use LibreNMS\Data\Store\MetricNames;
use LibreNMS\Exceptions\GraphException;
use LibreNMS\Exceptions\InsufficientDataException;

/**
 * Reads the values of the series of a graph from InfluxDBv2 with Flux queries.
 * Each series is one query, so every series gets its own result table with the same points.
 */
class InfluxSeriesReader implements SeriesReaderInterface
{
    // fewer points than this are not consolidated
    private const int MIN_POINTS = 10;

    public function __construct(
        private readonly InfluxDBv2 $store,
        private readonly MetricNames $metricNames = new MetricNames,
    ) {
    }

    /**
     * @param  array<string, DataSeries|SeriesSum>  $series
     *
     * @throws GraphException
     */
    public function read(array $series, int $from, int $to, int $points): SeriesData
    {
        $interval = self::interval($to - $from, max(self::MIN_POINTS, $points));
        $queries = [];

        foreach ($series as $key => $item) {
            if ($item instanceof SeriesSum) {
                // sums are added from the values of their members, there is nothing to query
                continue;
            }

            [$measurement, $tags] = $this->storedNames($item->metric);
            $filter = self::tagFilter($measurement, $tags);
            $fields = $item->field instanceof Formula ? $item->field->fields() : [$item->field];
            if ($item->field instanceof Formula) {
                $consolidations = ['avg'];
            } else {
                $consolidations = ['avg' => $item->field, 'min' => $item->minField ?? $item->field, 'max' => $item->maxField ?? $item->field];
            }

            foreach ($consolidations as $name => $field) {
                $queries[] = $key . '.' . $name . "\n" . self::query($measurement, $tags, $field, $name, $from, $to, $interval);
            }
        }

        if ($queries === []) {
            return new SeriesData;
        }

        // one query per consolidation, its result table holds the points of that series
        $values = [];
        $timestamps = [];
        foreach ($queries as $combined) {
            [$id, $query] = explode("\n", $combined, 2);
            $key = substr($id, 0, strrpos($id, '.'));
            $suffix = substr($id, strrpos($id, '.') + 1);

            try {
                $table = new InfluxCsvTable($this->store->query($query));
            } catch (\InfluxDB2\ApiException $e) {
                throw new GraphException(__('graph.errors.draw', ['message' => 'InfluxDB: ' . $e->getMessage()]), __('graph.errors.draw_short'), $e);
            }

            if (($points = $table->series()) !== []) {
                $values[$key][$suffix] = $points;
                $timestamps = array_merge($timestamps, array_keys($points));
            }
        }

        // align the series on the timestamps of the graph
        sort($timestamps);
        $timestamps = array_values(array_unique($timestamps));

        return new SeriesData($timestamps, self::values($series, $values, $timestamps));
    }

    /**
     * The Flux queries this reader runs for the series of a graph, for the "InfluxDB Query" toggle
     *
     * @param  array<string, DataSeries|SeriesSum>  $series
     */
    public function debugQueries(array $series, int $from, int $to, int $points): string
    {
        $interval = self::interval($to - $from, max(self::MIN_POINTS, $points));
        $queries = [];

        foreach ($series as $key => $item) {
            if ($item instanceof SeriesSum) {
                continue;
            }

            [$measurement, $tags] = $this->storedNames($item->metric);
            $fields = $item->field instanceof Formula ? $item->field->fields() : [$item->field];
            $consolidations = $item->field instanceof Formula
                ? ['avg']
                : ['avg' => $item->field, 'min' => $item->minField ?? $item->field, 'max' => $item->maxField ?? $item->field];

            foreach ($consolidations as $name => $field) {
                $queries[] = '# ' . $key . '.' . $name . "\n" . self::query($measurement, $tags, $field, $name, $from, $to, $interval);
            }
        }

        return implode("\n\n", $queries);
    }

    /**
     * The measurement and tags the metric is stored under, which are the legacy names
     * while datastore.canonical_metrics is off, see MetricNames
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function storedNames(MetricIdentity $metric): array
    {
        $legacy = $this->metricNames->storedAs($metric);

        return $legacy === null
            ? [$metric->measurement, self::blankTags($this->metricNames->tagsOf($metric))]
            : [$legacy->measurement, self::blankTags($legacy->tagsOf($metric))];
    }

    /**
     * The tag values as the datastore stores them, empty values are stored as _blank_.
     * The datastore treats 0 and "0" as empty too (PHP empty()), so they map to _blank_ as well.
     *
     * @param  array<string, scalar|null>  $tags
     * @return array<string, string>
     */
    private static function blankTags(array $tags): array
    {
        return array_map(fn ($value) => empty($value) ? '_blank_' : (string) $value, $tags);
    }

    /**
     * One Flux query that reads the consolidated points of one field of a metric.
     * $name is avg, min or max, which picks the aggregation of each window.
     */
    private static function query(string $measurement, array $tags, string $field, string $name, int $from, int $to, string $interval): string
    {
        $bucket = LibrenmsConfig::get('influxdbv2.bucket', 'librenms');
        $filter = self::tagFilter($measurement, $tags);
        $fn = match ($name) {
            'min' => 'min',
            'max' => 'max',
            default => 'mean',
        };

        return "from(bucket: \"$bucket\")\n"
            . "  |> range(start: $from, stop: $to)\n"
            . "  |> filter(fn: (r) => $filter)\n"
            . "  |> filter(fn: (r) => r._field == " . self::fluxString($field) . ")\n"
            . "  |> aggregateWindow(every: $interval, fn: $fn, createEmpty: false)\n"
            . "  |> keep(columns: [\"_time\", \"_value\", \"_field\"])\n"
            . "  |> pivot(rowKey: [\"_time\"], columnKey: [\"_field\"], valueColumn: \"_value\")";
    }

    /**
     * The aggregateWindow interval that consolidates the range to about $points points, as a Flux duration
     */
    private static function interval(int $range, int $points): string
    {
        $seconds = max(1, intdiv($range, max(1, $points)));

        foreach ([86400 => 'd', 3600 => 'h', 60 => 'm'] as $size => $unit) {
            if ($seconds >= $size && $seconds % $size === 0) {
                return ($seconds / $size) . $unit;
            }
        }

        return $seconds . 's';
    }

    /**
     * The Flux filter matching the measurement and tags a metric is stored under.
     * Flux identifiers that are not plain names are quoted, string values are escaped.
     *
     * @param  array<string, string>  $tags
     */
    private static function tagFilter(string $measurement, array $tags): string
    {
        $filters = ['r._measurement == ' . self::fluxString($measurement)];
        foreach ($tags as $tag => $value) {
            $filters[] = 'r.' . self::fluxIdentifier((string) $tag) . ' == ' . self::fluxString((string) $value);
        }

        return implode(' and ', $filters);
    }

    /**
     * A Flux string literal, quotes and backslashes escaped
     */
    private static function fluxString(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    /**
     * A Flux identifier: quoted unless it is a plain name, so tags like ifIndex are not read as keywords
     */
    private static function fluxIdentifier(string $name): string
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) ? $name : self::fluxString($name);
    }

    /**
     * Assemble the values of each requested series from the queried points, applying scale and offset,
     * calculating formulas and adding up sums
     *
     * @param  array<string, DataSeries|SeriesSum>  $series
     * @param  array<string, array<string, array<int, float>>>  $values  queried values by series id and consolidation
     * @param  list<int>  $timestamps
     * @return array<string, array{avg: list<float|null>, min: list<float|null>|null, max: list<float|null>|null}>
     */
    private static function values(array $series, array $values, array $timestamps): array
    {
        $result = [];
        $sums = [];

        foreach ($series as $key => $item) {
            if ($item instanceof SeriesSum) {
                $sums[$key] = $item;
                continue;
            }

            if (! isset($values[$key])) {
                continue;
            }

            $avg = self::aligned($values[$key]['avg'] ?? [], $timestamps);
            if ($item->field instanceof Formula) {
                $fields = [];
                foreach ($item->field->fields() as $field) {
                    $fields[$field] = self::aligned($values[$key]["$field.avg"] ?? [], $timestamps);
                }
                $avg = array_map(fn (int $i) => $item->field->evaluate(array_map(fn (array $values) => $values[$i] ?? null, $fields)), array_keys($timestamps));
            }

            $result[$key] = [
                'avg' => self::transform($avg, $item),
                'min' => isset($values[$key]['min']) ? self::aligned(self::transform(self::aligned($values[$key]['min'], $timestamps), $item), $timestamps) : null,
                'max' => isset($values[$key]['max']) ? self::aligned(self::transform(self::aligned($values[$key]['max'], $timestamps), $item), $timestamps) : null,
            ];
        }

        foreach ($sums as $key => $sum) {
            $members = array_filter($sum->series, fn (string $member) => isset($result[$member]));
            if ($members === []) {
                continue;
            }

            $avg = [];
            foreach ($timestamps as $index => $time) {
                $sum = 0.0;
                $found = false;
                foreach ($members as $member) {
                    if (($value = $result[$member]['avg'][$index] ?? null) !== null) {
                        $sum += $value;
                        $found = true;
                    }
                }
                $avg[$index] = $found ? $sum : null;
            }
            $result[$key] = ['avg' => $avg, 'min' => null, 'max' => null];
        }

        return $result;
    }

    /**
     * The values of a queried series aligned to the timestamps of the graph, null where there is no point
     *
     * @param  array<int, float>  $points  value by unix time
     * @param  list<int>  $timestamps
     * @return list<float|null>
     */
    private static function aligned(array $points, array $timestamps): array
    {
        return array_map(fn (int $time) => isset($points[$time]) ? $points[$time] : null, $timestamps);
    }

    /**
     * Apply the scale and offset of a series to its values
     *
     * @param  list<float|null>  $values
     * @return list<float|null>
     */
    private static function transform(array $values, DataSeries $series): array
    {
        if ($series->scale == 1 && $series->offset == 0) {
            return $values;
        }

        return array_map(fn (?float $value) => $value === null ? null : $value * $series->scale + $series->offset, $values);
    }
}