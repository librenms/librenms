<?php

/**
 * RrdNaming.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Steven Wilton
 * @author     Steven Wilton <swilton@fluentit.au>
 */

namespace LibreNMS\RRD;

use App\Data\TimeSeries\MetricIdentity;
use LibreNMS\Data\Store\MetricNames;
use LibreNMS\Util\Rewrite;

final readonly class RrdNaming
{
    private function __construct()
    {
    }

    public static function portName(int $port_id, ?string $suffix = null): string
    {
        return "port-id$port_id" . (empty($suffix) ? '' : '-' . $suffix);
    }

    /**
     * Public function to return the RRD filename for a given host and file.
     *
     * @param  string|array<string|int>  $filename
     */
    public static function name(string $hostname, array|string $filename): RrdPath
    {
        return RrdPath::make($hostname, (is_array($filename) ? implode('-', $filename) : $filename) . '.rrd');
    }

    public static function metricName(MetricIdentity $metric): RrdPath
    {
        return self::name($metric->group(), [$metric->measurement, ...array_values($metric->tagsInGroup())]);
    }

    /**
     * @return list<RrdPath>
     */
    public static function metricNames(MetricIdentity $metric): array
    {
        if ($metric->group() === '') {
            return [];
        }

        $names = app(MetricNames::class);
        $paths = [self::metricName($metric)];

        if ($legacy = $names->legacyOf($metric)) {
            $legacyPath = self::name($metric->group(), $legacy->rrdNameOf($metric) ?? $legacy->measurement);
            if ($legacyPath->relativePath() !== $paths[0]->relativePath()) {
                $paths[] = $legacyPath;
            }
        }

        return $names->isCanonical() ? $paths : array_reverse($paths);
    }

    public static function safeName(string $name): string
    {
        return preg_replace('/[^a-zA-Z0-9,._\-]/', '_', $name);
    }

    /**
     * Remove invalid characters from the RRD description.
     */
    public static function safeDescr(string $descr): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9,._\-\/\ ]/', ' ', $descr);
    }

    /**
     * Escape strings and set them to a fixed length for RRDtool.
     */
    public static function fixedSafeDescr(string $descr, int $length): string
    {
        $result = Rewrite::shortenIfName($descr);
        $result = str_replace(["'", '"', "\n", "\r"], '', $result);

        if (is_numeric($length)) {
            $substr_count_length = $length <= 0 ? null : min(strlen($descr), $length);
            $extra = substr_count($descr, ':', 0, $substr_count_length);
            $result = substr(str_pad($result, $length), 0, $length + $extra);
            if ($extra > 0) {
                $result = substr($result, 0, -1 * $extra);
            }
        }

        return str_replace(':', '\:', $result) . ' ';
    }
}
