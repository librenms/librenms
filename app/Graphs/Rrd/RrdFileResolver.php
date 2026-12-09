<?php

namespace App\Graphs\Rrd;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\Rrd;
use LibreNMS\Data\Store\MetricNames;

/**
 * Finds the existing rrd file of a metric, checking each file once
 */
class RrdFileResolver
{
    /** @var array<string, bool> relative path to whether the file exists */
    private array $exists = [];

    /**
     * Prefers the file the poller writes to, a metric stored under its other name is still found.
     * A metric rrd keeps in several files (see RrdLayout) has a file for each field, it is only found with the field.
     *
     * @param  string|null  $field  the field to read, the file of a metric kept in one file holds all of them
     * @return string|null The path to the RRD file, relative to the rrd directory, if it exists, null otherwise.
     */
    public function pathFor(MetricIdentity $metric, ?string $field = null): ?string
    {
        $layout = app(MetricNames::class)->rrdLayoutOf($metric);
        if ($layout === null) {
            $paths = Rrd::metricNames($metric);
        } else {
            $location = $field === null || $metric->group() === '' ? null : $layout->locate($metric, $field);
            $paths = $location === null ? [] : [Rrd::name($metric->group(), $location['rrd_name'])];
        }

        foreach ($paths as $path) {
            $file = $path->relativePath();

            if ($this->exists[$file] ??= Rrd::checkRrdExists($path)) {
                return $file;
            }
        }

        return null;
    }
}
