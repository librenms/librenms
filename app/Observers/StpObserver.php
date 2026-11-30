<?php

namespace App\Observers;

use App\Models\Eventlog;
use App\Models\Stp;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\Time;

class StpObserver
{
    /**
     * Handle the Stp "updating" event.
     *
     * @param  Stp  $stp
     * @return void
     */
    public function updating(Stp $stp)
    {
        if ($stp->isDirty('designatedRoot')) {
            Eventlog::log('STP designated root changed: ' . $stp->getOriginal('designatedRoot') . ' > ' . $stp->designatedRoot, $stp->device_id, 'stp', Severity::Warning);
        }

        if ($stp->isDirty('rootPort')) {
            Eventlog::log('STP root port changed: ' . $stp->getOriginal('rootPort') . ' > ' . $stp->rootPort, $stp->device_id, 'stp', Severity::Warning);
        }

        // dot1dStpTopChanges is the authoritative counter of topology changes, so key the event off it.
        // Detecting a change from dot1dStpTimeSinceTopologyChange decreasing is wrong for agents that
        // implement that timer as a countdown (e.g. FS/Ruijie FSOS), which then logs a topology change
        // on every poll even though the topology is stable.
        if ($stp->isDirty('topChanges') && (int) $stp->topChanges > (int) $stp->getOriginal('topChanges')) {
            $time = Time::formatInterval((int) $stp->getOriginal('timeSinceTopologyChange'));
            Eventlog::log('STP topology changed after: ' . $time, $stp->device_id, 'stp', Severity::Warning);
        }
    }
}
