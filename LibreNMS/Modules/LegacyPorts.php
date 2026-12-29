<?php

declare(strict_types=1);

namespace LibreNMS\Modules;

use App\Models\Device;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\OS;

/**
 * Ports module version 1. Delete this class and its case in Module::fromName() with the procedural files.
 */
class LegacyPorts extends Ports
{
    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function discover(OS $os): void
    {
        new LegacyModule('ports')->discover($os);
    }

    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        new LegacyModule('ports')->poll($os, $datastore);
    }
}
