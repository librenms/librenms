<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\Ospf;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\InMemoryDbTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class OspfTest extends InMemoryDbTestCase
{
    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->device = Device::factory()->create(['os' => 'nokia-isam']);
    }

    public function testNokiaIsamOspfIsFoundInTheIhub(): void
    {
        $this->assertSame(['' => '192.0.2.2'], $this->poll(['ihub' => '192.0.2.2']));
    }

    public function testNokiaIsamPrefersOspfInTheDefaultContext(): void
    {
        $this->assertSame(['' => '192.0.2.1'], $this->poll(['' => '192.0.2.1', 'ihub' => '192.0.2.2']));
    }

    public function testNokiaIsamIhubVrfIsNotStoredTwice(): void
    {
        $this->device->vrfs()->create(['vrf_oid' => 'ihub', 'vrf_name' => 'ihub', 'context_name' => 'ihub', 'context_verified' => true]);

        $this->assertSame(['ihub' => '192.0.2.2'], $this->poll(['ihub' => '192.0.2.2']));
    }

    /**
     * @param  array<string, string>  $errors
     */
    #[DataProvider('failures')]
    public function testNokiaIsamKeepsOspfWhenAContextFails(array $errors): void
    {
        $this->poll(['ihub' => '192.0.2.2']);

        $this->assertSame(['' => '192.0.2.2'], $this->poll([], $errors));
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function failures(): array
    {
        return [
            'ihub times out' => [['ihub' => 'Timeout: No Response from udp:127.0.0.1:161']],
            'ihub is rejected' => [['ihub' => 'Bad context specified']],
            'default context times out' => [['' => 'Timeout: No Response from udp:127.0.0.1:161']],
        ];
    }

    public function testNokiaIsamOspfIsRemovedWhenNoContextHasIt(): void
    {
        $this->poll(['ihub' => '192.0.2.2']);

        $this->assertSame([], $this->poll([]));
    }

    public function testNokiaIsamWithoutIhubIsNotAskedForIt(): void
    {
        $this->poll(['ihub' => '192.0.2.2']);
        $this->device->setAttrib('ports_hub_context', '');

        $this->assertSame([], $this->poll(['ihub' => '192.0.2.2']));
    }

    /**
     * @param  array<string, string>  $routerIds  by the context that has OSPF
     * @param  array<string, string>  $errors  by the context that fails
     * @return array<string, string> the saved router ids by context
     */
    private function poll(array $routerIds, array $errors = []): array
    {
        $this->mock(SnmpBackendInterface::class)->allows('walk')->andReturnUsing(function (string $target, string $oid, SnmpConfig $config, SnmpQueryOptions $options) use ($routerIds, $errors): SnmpResponse {
            if (isset($errors[$options->context])) {
                return new SnmpResponse([], $errors[$options->context], 1);
            }

            return new SnmpResponse($oid === 'OSPF-MIB::ospfGeneralGroup' && isset($routerIds[$options->context]) ? [
                'OSPF-MIB::ospfRouterId.0' => $routerIds[$options->context],
                'OSPF-MIB::ospfAdminStat.0' => 'enabled',
                'OSPF-MIB::ospfVersionNumber.0' => 'version2',
                'OSPF-MIB::ospfAreaBdrRtrStatus.0' => 'false',
                'OSPF-MIB::ospfASBdrRtrStatus.0' => 'false',
                'OSPF-MIB::ospfExternLsaCount.0' => '0',
                'OSPF-MIB::ospfExternLsaCksumSum.0' => '0',
                'OSPF-MIB::ospfTOSSupport.0' => 'false',
                'OSPF-MIB::ospfOriginateNewLsas.0' => '1',
                'OSPF-MIB::ospfRxNewLsas.0' => '1',
            ] : []);
        });

        DeviceCache::setPrimary($this->device->device_id);
        $deviceArray = DeviceCache::refresh($this->device->device_id)->toArray();
        (new Ospf)->poll(OS::make($deviceArray), Mockery::spy(DataStorageInterface::class));

        return $this->device->ospfInstances()->pluck('ospfRouterId', 'context_name')->all();
    }
}
