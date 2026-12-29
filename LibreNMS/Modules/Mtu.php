<?php

namespace LibreNMS\Modules;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Illuminate\Support\Facades\Log;
use LibreNMS\Data\Source\Icmp\Ping;
use LibreNMS\Enum\MtuFragOption;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Methods\IcmpPollingMethod;

/**
 * Tests that packets of mtu_options.bytes reach the device, the result is stored in devices.mtu_status
 */
class Mtu implements Module
{
    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Icmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return false;
    }

    public function discover(OS $os): void
    {
    }

    /**
     * Only test when a size is set and the device answered ping
     */
    public function shouldPoll(OS $os): bool
    {
        return LibrenmsConfig::get('mtu_options.bytes') !== null
            && $os->getMethodResults()->isAvailable(PollingMethodType::Icmp);
    }

    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        $device = $os->getDevice();
        $bytes = (int) LibrenmsConfig::get('mtu_options.bytes');
        $fragmentation = MtuFragOption::tryFrom((string) LibrenmsConfig::get('mtu_options.fragmentation')) ?? MtuFragOption::Default;
        $addressFamily = app(IcmpPollingMethod::class)->resolveAddressFamily($device);

        $device->mtu_status = app(Ping::class)->testMtu($device->pollerTarget(), $bytes, $fragmentation, $addressFamily);

        Log::info("MTU $bytes ($fragmentation->value): " . ($device->mtu_status ? 'ok' : 'failed'));
    }

    /**
     * A failed status is the only data, it stays until cleared or the test passes
     */
    public function dataExists(Device $device): bool
    {
        return ! $device->mtu_status;
    }

    public function cleanup(Device $device): int
    {
        if ($device->mtu_status) {
            return 0;
        }

        $device->mtu_status = true;

        return (int) $device->save();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return null;
    }
}
