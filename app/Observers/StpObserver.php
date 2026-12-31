<?php

namespace App\Observers;

use App\Models\Eventlog;
use App\Models\Stp;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\Time;

class StpObserver
{
    public function creating(Stp $stp): void
    {
        $stp->topChanges ??= 0;
    }

    /**
     * Handle the Stp "updating" event.
     */
    public function updating(Stp $stp): void
    {
        if ($stp->isDirty('designatedRoot')) {
            Eventlog::log('STP designated root changed: ' . $stp->getOriginal('designatedRoot') . ' > ' . $stp->designatedRoot, $stp->device_id, 'stp', Severity::Warning);
        }

        if ($stp->isDirty('rootPort')) {
            Eventlog::log('STP root port changed: ' . $stp->getOriginal('rootPort') . ' > ' . $stp->rootPort, $stp->device_id, 'stp', Severity::Warning);
        }

        if ($this->topologyChanged($stp)) {
            $time = Time::formatInterval((int) $stp->getOriginal('timeSinceTopologyChange'));
            Eventlog::log('STP topology changed after: ' . $time, $stp->device_id, 'stp', Severity::Warning);
        }
    }

    private function topologyChanged(Stp $stp): bool
    {
        $topChanges = (int) $stp->topChanges;
        $previousTopChanges = (int) $stp->getOriginal('topChanges');

        if ($topChanges > 0 || $previousTopChanges > 0) {
            return $topChanges > $previousTopChanges;
        }

        return $stp->isDirty('timeSinceTopologyChange') && $stp->timeSinceTopologyChange < $stp->getOriginal('timeSinceTopologyChange');
    }
}
