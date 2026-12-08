<?php

namespace App\Data\Graphing;

use App\Data\TimeSeries\SeriesData;
use LibreNMS\Exceptions\GraphException;

/**
 * Reads the values of the series of a graph from the primary time series database.
 * Implementations are independent of the datastore the data is kept in, see SeriesReaderFactory.
 */
interface SeriesReaderInterface
{
    /**
     * Values are in the units of the series. The lowest and highest of formulas and sums are those of their averages,
     * so they are left out. Sums add up the series listed before them.
     *
     * @param  array<string, DataSeries|SeriesSum>  $series  keyed like the requested series, sums listed after their members
     * @param  int  $from  unix time
     * @param  int  $to  unix time
     * @param  int  $points  longer ranges are consolidated to about this many points
     * @return SeriesData the timestamps and the values of each series that has data, null where there is none
     *
     * @throws GraphException
     */
    public function read(array $series, int $from, int $to, int $points): SeriesData;
}