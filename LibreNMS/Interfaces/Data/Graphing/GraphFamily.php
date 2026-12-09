<?php

namespace LibreNMS\Interfaces\Data\Graphing;

/**
 * A graph class drawing several subtypes that differ only in what they show.
 * It is named after the prefix the subtypes share: App\Graphs\Application\OslvMonitorGraph draws oslv_monitor_rss.
 */
interface GraphFamily extends GraphInterface
{
    /**
     * The subtypes the class draws, such as ['oslv_monitor_rss', 'oslv_monitor_vsz']
     *
     * @return list<string>
     */
    public static function subtypes(): array;
}
