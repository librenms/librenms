<?php

declare(strict_types=1);

namespace App\Data\TimeSeries;

use Illuminate\Support\Arr;

/**
 * The names a metric was stored under before its identity was cleaned up, see MetricNames
 */
final readonly class LegacyMetric
{
    /**
     * @param  array<string, string>  $tags  the name of each tag that was stored, by its tag or label name in the identity. The hostname was added by the datastores.
     * @param  list<string>|null  $rrdName  the parts of the rrd file name, {tag} is the value of a tag of the identity. Null when the file was named after the measurement.
     * @param  string  $fieldPrefix  the start of the field names that was dropped, except in rrd files
     * @param  array<string, string>  $rrdFields  field names renamed in legacy rrd files, canonical => legacy
     */
    public function __construct(
        public string $measurement,
        public array $tags = [],
        public ?array $rrdName = null,
        public string $fieldPrefix = '',
        public array $rrdFields = [],
    ) {
    }

    /**
     * Legacy tags were filled from tags and labels alike
     *
     * @return array<string, scalar|null>
     */
    public function tagsOf(MetricIdentity $metric): array
    {
        $values = $metric->tags + $metric->labels;
        $tags = [];
        foreach ($this->tags as $name => $legacyName) {
            if (array_key_exists($name, $values)) {
                $tags[$legacyName] = $values[$name];
            }
        }

        return $tags;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function fieldsOf(array $fields): array
    {
        if ($this->rrdFields !== []) {
            $mapped = [];
            foreach ($fields as $name => $value) {
                $mapped[$this->rrdField($name)] = $value;
            }
            $fields = $mapped;
        }

        return Arr::prependKeysWith($fields, $this->fieldPrefix);
    }

    public function rrdField(string $field): string
    {
        return $this->rrdFields[$field] ?? $field;
    }

    /**
     * @return list<string>|null null when the file was named after the measurement
     */
    public function rrdNameOf(MetricIdentity $metric): ?array
    {
        if ($this->rrdName === null) {
            return null;
        }

        $values = [];
        foreach ($metric->tags as $name => $value) {
            $values['{' . $name . '}'] = (string) $value;
        }

        return array_map(fn (string $part): string => strtr($part, $values), $this->rrdName);
    }
}
