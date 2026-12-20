<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\OspfInstance;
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
    private const array INSTANCE = [
        'OSPF-MIB::ospfRouterId.0' => '192.0.2.1',
        'OSPF-MIB::ospfAdminStat.0' => 'enabled',
        'OSPF-MIB::ospfVersionNumber.0' => 'version2',
        'OSPF-MIB::ospfAreaBdrRtrStatus.0' => 'false',
        'OSPF-MIB::ospfASBdrRtrStatus.0' => 'false',
        'OSPF-MIB::ospfExternLsaCount.0' => '0',
        'OSPF-MIB::ospfExternLsaCksumSum.0' => '0',
        'OSPF-MIB::ospfTOSSupport.0' => 'false',
        'OSPF-MIB::ospfOriginateNewLsas.0' => '1',
        'OSPF-MIB::ospfRxNewLsas.0' => '1',
    ];

    /** @var list<string> */
    private array $instanceWalks = [];

    /**
     * @param  array<string, array<string, array<string, string>>|string>  $answers
     * @param  list<string>  $routerIds
     * @param  list<string>  $contexts
     */
    #[DataProvider('ihubAnswers')]
    public function testIhubIsTriedWhenTheDefaultContextHasNoOspf(array $answers, array $routerIds, array $contexts): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        OspfInstance::factory()->create(['device_id' => $device->device_id, 'context_name' => '', 'ospfRouterId' => '198.51.100.1']);
        $this->fakeWalks($answers);

        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        (new Ospf)->poll(OS::make($deviceArray), Mockery::spy(DataStorageInterface::class));

        $this->assertSame($routerIds, $device->ospfInstances()->pluck('ospfRouterId')->all());
        $this->assertSame($contexts, $this->instanceWalks);
    }

    /**
     * @return array<string, array{array<string, array<string, array<string, string>>|string>, list<string>, list<string>}>
     */
    public static function ihubAnswers(): array
    {
        return [
            'ihub does not answer' => [['' => [], 'ihub' => 'Timeout: No Response from udp:127.0.0.1:161'], ['198.51.100.1'], ['', 'ihub']],
            'no ihub on SNMPv3' => [['' => [], 'ihub' => 'Bad context specified'], [], ['', 'ihub']],
            'ihub has no OSPF' => [['' => [], 'ihub' => []], [], ['', 'ihub']],
            'default context has OSPF' => [['' => ['OSPF-MIB::ospfGeneralGroup' => self::INSTANCE], 'ihub' => 'Timeout: No Response from udp:127.0.0.1:161'], ['192.0.2.1'], ['']],
        ];
    }

    /**
     * Answers per context, by walked OID. A context set to an error message fails every walk with it.
     *
     * @param  array<string, array<string, array<string, string>>|string>  $answers
     */
    private function fakeWalks(array $answers): void
    {
        $this->mock(SnmpBackendInterface::class)->allows('walk')->andReturnUsing(function (string $target, string $oid, SnmpConfig $config, SnmpQueryOptions $options) use ($answers): SnmpResponse {
            if ($oid === 'OSPF-MIB::ospfGeneralGroup') {
                $this->instanceWalks[] = $options->context;
            }
            $answer = $answers[$options->context] ?? [];

            return is_string($answer)
                ? new SnmpResponse([], $answer, 1)
                : new SnmpResponse($answer[$oid] ?? []);
        });
    }
}
