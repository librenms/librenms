<?php

namespace App\Graphs;

use App\Data\Graphing\SeriesReaderInterface;
use App\Facades\LibrenmsConfig;
use App\Graphs\Influxdb\InfluxSeriesReader;
use App\Graphs\Rrd\RrdSeriesReader;

/**
 * Chooses the series reader for the configured time series database.
 * Graph images and browser data read from InfluxDB V2 when the setting says so and it is enabled,
 * everything else is read from RRDcached.
 */
class SeriesReaderFactory
{
    public static function make(): SeriesReaderInterface
    {
        return self::prefersInfluxdb()
            ? app(InfluxSeriesReader::class)
            : app(RrdSeriesReader::class);
    }

    /**
     * Whether graphs are drawn from InfluxDB V2 instead of RRDcached.
     * Only graphs defined by classes read from InfluxDB, legacy graphs are drawn with rrdtool.
     */
    public static function prefersInfluxdb(): bool
    {
        return LibrenmsConfig::get('webui.graph_tsdb') === 'influxdbv2'
            && LibrenmsConfig::get('influxdbv2.enable', false);
    }
}