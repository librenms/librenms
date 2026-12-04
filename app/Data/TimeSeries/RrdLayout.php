<?php

namespace App\Data\TimeSeries;

use LibreNMS\RRD\RrdDefinition;

/**
 * How rrd keeps a metric whose fields are spread over several files.
 * A metric without a layout is one file, holding each field under its own dataset.
 * The layout is fixed: unlike LegacyMetric it does not change with datastore.canonical_metrics.
 */
final readonly class RrdLayout
{
    /**
     * @param  list<RrdFile>  $files  a field is kept in the first file that holds it, fields no file holds are not kept by rrd
     */
    public function __construct(public array $files)
    {
    }

    /**
     * The rrd writes a record of the metric is split into, one for each file, in the order of the fields.
     * ['rss' => 1, 'vsz' => 2] with a file per field gives:
     * [['rrd_name' => [..., 'totals_rss'], 'values' => ['data' => 1], 'definition' => $def], ['rrd_name' => [..., 'totals_vsz'], ...]]
     *
     * @param  array<string, scalar|null>  $fields
     * @return list<array{rrd_name: list<string>, values: array<string, scalar|null>, definition: RrdDefinition}>
     */
    public function writesOf(MetricIdentity $metric, array $fields): array
    {
        $writes = [];
        foreach ($fields as $field => $value) {
            $file = $this->fileOf((string) $field);
            if ($file === null) {
                continue;
            }

            $rrdName = $file->rrdNameOf($metric, (string) $field);
            $key = implode('-', $rrdName);
            $writes[$key] ??= ['rrd_name' => $rrdName, 'values' => [], 'definition' => $file->definition];
            $writes[$key]['values'][$file->datasetOf((string) $field)] = $value;
        }

        return array_values($writes);
    }

    /**
     * Where a field is read from, null when rrd does not keep it
     *
     * @return array{rrd_name: list<string>, dataset: string}|null
     */
    public function locate(MetricIdentity $metric, string $field): ?array
    {
        $file = $this->fileOf($field);

        return $file === null ? null : ['rrd_name' => $file->rrdNameOf($metric, $field), 'dataset' => $file->datasetOf($field)];
    }

    private function fileOf(string $field): ?RrdFile
    {
        return array_find($this->files, fn (RrdFile $file) => $file->holds($field));
    }
}
