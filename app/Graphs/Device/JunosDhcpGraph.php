<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

/**
 * Rate of DHCP messages, those sent to clients are drawn below the axis
 */
abstract class JunosDhcpGraph extends DeviceGraph
{
    abstract protected function measurement(): string;

    /** @return list<string> */
    abstract protected function receivedMessages(): array;

    /** @return list<string> */
    abstract protected function sentMessages(): array;

    public function getTitle(): string
    {
        return __('graph.device.' . $this->measurement() . '.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric($this->measurement());
        $sent = $this->sentMessages();
        $series = [];

        foreach ([...$this->receivedMessages(), ...$sent] as $message) {
            $series[$message] = new DataSeries(
                metric: $metric,
                field: $message,
                description: __("graph.device.junos_dhcp.$message"),
                scale: 60,
                style: new SeriesStyle(invert: in_array($message, $sent, true)),
            );
        }

        return $series;
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(
            unitsExponent: 0,
            palette: 'rainbow',
            verticalLabel: __('graph.device.junos_dhcp.messages_per_minute'),
        );
    }
}
