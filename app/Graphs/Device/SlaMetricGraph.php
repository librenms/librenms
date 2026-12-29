<?php

namespace App\Graphs\Device;

use App\Models\Sla;
use LibreNMS\Exceptions\NoGraphData;

/**
 * A graph of one SLA of a device, the SLA must belong to the requested device
 */
abstract class SlaMetricGraph extends DeviceGraph
{
    private ?Sla $sla = null;

    protected function validation(): array
    {
        return ['id' => 'required|integer'];
    }

    protected function isAuthorized(): bool
    {
        return $this->findSla() instanceof Sla && parent::isAuthorized();
    }

    public function getTitle(): string
    {
        $sla = $this->sla();

        return $this->device()->display . '::' . trim(__('graph.device.sla.title', ['nr' => $sla->sla_nr, 'tag' => $sla->tag ?: $sla->owner]));
    }

    /**
     * @throws NoGraphData
     */
    protected function sla(): Sla
    {
        return $this->findSla() ?? throw new NoGraphData;
    }

    private function findSla(): ?Sla
    {
        if ($this->params->id === null || $this->params->deviceId === null) {
            return null;
        }

        return $this->sla ??= Sla::with('device')
            ->where('sla_id', $this->params->id)
            ->where('device_id', $this->params->deviceId)
            ->first();
    }
}
