<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Port;
use App\Models\Vrf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Modules\Ipv4Addresses;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class Ipv4AddressesTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testAddressesAreOnlyRemovedWhenEveryContextAnswers(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        Port::factory()->for($device)->create(['ifIndex' => 3]);
        Vrf::factory()->for($device)->create(['context_name' => 'red', 'context_verified' => true, 'context_enabled' => true]);
        $addresses = fn (): array => $device->ipv4()->orderBy('ipv4_address')->pluck('context_name', 'ipv4_address')->all();

        $this->discover($device, ['' => '192.0.2.1', 'red' => '198.51.100.1']);
        $this->assertSame(['192.0.2.1' => '', '198.51.100.1' => 'red'], $addresses());

        $this->discover($device, ['' => '192.0.2.1', 'red' => null]);
        $this->assertSame(['192.0.2.1' => '', '198.51.100.1' => 'red'], $addresses());

        $this->discover($device, ['' => '192.0.2.1', 'red' => '']);
        $this->assertSame(['192.0.2.1' => ''], $addresses());
    }

    /**
     * @param  array<string, string|null>  $contexts  the address of each context, empty for none and null for no answer
     */
    private function discover(Device $device, array $contexts): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid, mixed $config, SnmpQueryOptions $options) use ($contexts): SnmpResponse {
            $address = $contexts[$options->context];
            if ($address === null) {
                return new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.9:161', 1);
            }

            return new SnmpResponse($address === '' ? [] : ["$oid.$address" => match ($oid) {
                'IP-MIB::ipAdEntAddr' => $address,
                'IP-MIB::ipAdEntIfIndex' => '3',
                default => '255.255.255.0',
            }]);
        });
        $this->app->instance(SnmpBackendInterface::class, $backend);

        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        (new Ipv4Addresses)->discover(OS::make($deviceArray));
    }
}
