<?php

namespace App\Data\TimeSeries;

use LibreNMS\RRD\RrdDefinition;

/**
 * One rrd file of an RrdLayout: a file holding the fields it lists, or a file for each field.
 * {tag} in the file name is the value of a tag of the identity, {field} the name of the field of a file per field.
 */
final readonly class RrdFile
{
    /**
     * @param  list<string>  $rrdName  the parts of the rrd file name
     * @param  array<string, string>|null  $datasets  field => the dataset it is kept under, null for a file per field
     * @param  string  $dataset  the dataset of a file per field
     */
    private function __construct(
        public array $rrdName,
        public RrdDefinition $definition,
        public ?array $datasets,
        public string $dataset,
    ) {
    }

    /**
     * A file holding the listed fields, such as ['rss' => 'rss', 'copy-on-write-faults' => 'cow_faults']
     *
     * @param  list<string>  $rrdName
     * @param  array<string, string>  $datasets  field => the dataset it is kept under, the definition must have each dataset
     */
    public static function of(array $rrdName, array $datasets, RrdDefinition $definition): self
    {
        return new self($rrdName, $definition, $datasets, '');
    }

    /**
     * A file for each field, such as ['app', '{name}', '{app_id}', 'totals_{field}'], each keeping its value under one dataset
     *
     * @param  list<string>  $rrdName
     */
    public static function perField(array $rrdName, RrdDefinition $definition, string $dataset = 'data'): self
    {
        return new self($rrdName, $definition, null, $dataset);
    }

    public function holds(string $field): bool
    {
        return $this->datasets === null || isset($this->datasets[$field]);
    }

    public function datasetOf(string $field): string
    {
        return $this->datasets[$field] ?? $this->dataset;
    }

    /**
     * The file name of the file holding the field, such as ['app', 'oslv_monitor', '5', 'totals_rss']
     *
     * @return list<string>
     */
    public function rrdNameOf(MetricIdentity $metric, string $field): array
    {
        $values = ['{field}' => $field];
        foreach ($metric->tags as $name => $value) {
            $values['{' . $name . '}'] = (string) $value;
        }

        return array_map(fn (string $part): string => strtr($part, $values), $this->rrdName);
    }
}
