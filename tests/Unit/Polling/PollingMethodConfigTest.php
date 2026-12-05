<?php

namespace LibreNMS\Tests\Unit\Polling;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DeviceAttrib;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Polling\Method\Config\BmcConfig;
use LibreNMS\Polling\Method\Config\IpmiConfig;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\Config\UnixAgentConfig;
use LibreNMS\Polling\Method\Methods\BmcPollingMethod;
use LibreNMS\Polling\Method\Methods\IcmpPollingMethod;
use LibreNMS\Polling\Method\Methods\IpmiPollingMethod;
use LibreNMS\Polling\Method\Methods\PollingMethod;
use LibreNMS\Polling\Method\Methods\ProxmoxApiPollingMethod;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Polling\Method\Methods\UnixAgentPollingMethod;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\Tests\TestCase;

final class PollingMethodConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]); // secret data is encrypted
    }

    public function testUnsetSettingsUseTheConfiguredDefaults(): void
    {
        LibrenmsConfig::set('snmp.transports', ['tcp', 'udp']);
        LibrenmsConfig::set('snmp.port', 1161);
        LibrenmsConfig::set('snmp.timeout', 2.5);
        LibrenmsConfig::set('snmp.retries', 3);
        LibrenmsConfig::set('unix-agent.port', 6557);
        LibrenmsConfig::set('unix-agent.connection-timeout', 7);
        $device = new Device(['hostname' => 'example.com']);

        $snmp = $this->config(new SnmpPollingMethod, $this->deviceMethod(PollingMethodType::Snmp, device: $device));
        $this->assertSame('tcp', $snmp->transport);
        $this->assertSame(1161, $snmp->port);
        $this->assertSame(2.5, $snmp->timeout);
        $this->assertSame(3, $snmp->retries);

        $unixAgent = (new UnixAgentPollingMethod)->config($device);
        $this->assertSame(6557, $unixAgent->port);
        $this->assertSame(7, $unixAgent->timeout);

        $this->assertSame('default', (new IcmpPollingMethod)->config($device)->ipVersion);
    }

    public function testStoredSettingsOverrideDefaults(): void
    {
        $method = new SnmpPollingMethod;
        $config = $this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['transport' => 'tcp', 'max_oid' => 20]));

        $this->assertSame('tcp', $config->transport);
        $this->assertSame(20, $config->maxOid);
        $this->assertSame($method->defaults()['port'], $config->port);

        $this->assertSame('ipv6', $this->config(new IcmpPollingMethod, $this->deviceMethod(PollingMethodType::Icmp, ['ip_version' => 'ipv6']))->ipVersion);
        $this->assertSame(6557, $this->config(new UnixAgentPollingMethod, $this->deviceMethod(PollingMethodType::UnixAgent, ['port' => 6557]))->port);
    }

    public function testSecretIsFilledIntoConfig(): void
    {
        $v2c = $this->deviceMethod(PollingMethodType::Snmp, ['port' => 1161], ['community' => 'shared']);
        $v1 = $this->deviceMethod(PollingMethodType::Snmp, ['version' => 'v1'], ['community' => 'shared']);
        $v3 = $this->deviceMethod(PollingMethodType::Snmp, [], [
            'authlevel' => 'authPriv',
            'authname' => 'user1',
            'authpass' => 'pass12345',
            'cryptopass' => 'crypt12345',
        ]);

        $method = new SnmpPollingMethod;
        $v2cConfig = $this->config($method, $v2c);
        $this->assertSame('v2c', $v2cConfig->version);
        $this->assertSame('shared', $v2cConfig->community);
        $this->assertSame(1161, $v2cConfig->port);

        $v1Config = $this->config($method, $v1);
        $this->assertSame('v1', $v1Config->version); // a community may be used as v1
        $this->assertSame('shared', $v1Config->community);

        $v3Config = $this->config($method, $v3);
        $this->assertSame('v3', $v3Config->version);
        $this->assertNull($v3Config->community);
        $this->assertSame('user1', $v3Config->authname);
        $this->assertSame('AES', $v3Config->cryptoalgo); // secret data default
    }

    public function testSnmpDefaultsFollowDeviceOs(): void
    {
        LibrenmsConfig::set('os.test-os.snmp.max_repeaters', 3);
        $device = new Device(['os' => 'test-os']);

        $this->assertSame(3, (new SnmpPollingMethod)->defaults($device)['max_repeaters']);

        // nothing stored, so the OS default is used rather than pinned
        $this->assertSame(3, $this->config(new SnmpPollingMethod, $this->deviceMethod(PollingMethodType::Snmp, device: $device))->maxRepeaters);
    }

    public function testSnmpBulkSettingIsUsedExceptForV1(): void
    {
        $method = new SnmpPollingMethod;
        $community = ['community' => 'shared'];
        $v3 = ['authlevel' => 'noAuthNoPriv', 'authname' => 'user1'];

        $this->assertTrue($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, [], $community))->bulk);
        $this->assertFalse($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['bulk' => false], $community))->bulk);
        $this->assertFalse($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['bulk' => false], $v3))->bulk);

        // v1 has no GETBULK, whatever the setting or OS default
        $this->assertFalse($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['version' => 'v1'], $community))->bulk);
        $this->assertFalse($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['version' => 'v1', 'bulk' => true], $community))->bulk);

        // the version setting only applies to a community, so v3 keeps bulk
        $this->assertTrue($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['version' => 'v1'], $v3))->bulk);
    }

    public function testSnmpBulkDefaultFollowsOsSetting(): void
    {
        LibrenmsConfig::set('os.test-os.snmp_bulk', false);
        $device = new Device(['hostname' => 'example.com', 'os' => 'test-os']);
        $method = new SnmpPollingMethod;

        $this->assertFalse($method->defaults($device)['bulk']);
        $this->assertFalse($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, device: $device))->bulk);
        $this->assertTrue($this->config($method, $this->deviceMethod(PollingMethodType::Snmp, ['bulk' => true], device: $device))->bulk); // stored setting wins
    }

    public function testSnmpTransportDefaultFollowsConfig(): void
    {
        LibrenmsConfig::set('snmp.transports.0', 'tcp6');

        $this->assertSame('tcp6', $this->config(new SnmpPollingMethod, $this->deviceMethod(PollingMethodType::Snmp))->transport);
    }

    public function testIpmiHostnameDefaultsToDeviceHostname(): void
    {
        $device = new Device(['hostname' => 'switch.example.com']);
        $method = new IpmiPollingMethod;

        $config = $this->config($method, $this->deviceMethod(PollingMethodType::BmcIpmi, device: $device));
        $this->assertSame('switch.example.com', $config->hostname);
        $this->assertNull($config->port); // left to ipmitool
        $this->assertNull($config->timeout);
        $this->assertSame('', $config->type); // detected

        $config = $this->config($method, $this->deviceMethod(PollingMethodType::BmcIpmi, [
            'hostname' => 'ipmi.example.com',
            'port' => 6230,
            'ciphersuite' => 3,
            'type' => 'lanplus',
        ], device: $device));
        $this->assertSame('ipmi.example.com', $config->hostname);
        $this->assertSame(6230, $config->port);
        $this->assertSame(3, $config->ciphersuite);
        $this->assertSame('lanplus', $config->type);
    }

    public function testBmcDefaultsToTheIpmiHostAndUsesTheHostSnmpSettings(): void
    {
        $ipmi = new DevicePollingMethod(['method_type' => PollingMethodType::BmcIpmi, 'settings' => ['hostname' => 'bmc.example.com']]);
        $snmp = new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'settings' => ['port' => 1161]]);
        $snmp->setRelation('secret', new Secret(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => 'shared']]));
        $device = new Device(['hostname' => 'host.example.com']);
        $device->setRelation('pollingMethods', new Collection([$ipmi, $snmp]));

        $method = new BmcPollingMethod;
        $config = $this->config($method, $this->deviceMethod(PollingMethodType::BmcSnmp, device: $device));

        $this->assertInstanceOf(BmcConfig::class, $config);
        $this->assertSame('bmc.example.com', $config->hostname); // the IPMI host
        $this->assertSame(1161, $config->port); // the host's SNMP settings
        $this->assertSame('shared', $config->community); // the host's SNMP credential
    }

    public function testBmcStoredHostnameAndSecretWin(): void
    {
        $device = new Device(['hostname' => 'host.example.com']);
        $method = new BmcPollingMethod;
        $deviceMethod = $this->deviceMethod(PollingMethodType::BmcSnmp, ['hostname' => 'idrac.example.com'], ['community' => 'bmc-community'], $device);

        $config = $this->config($method, $deviceMethod);

        $this->assertSame('idrac.example.com', $config->hostname);
        $this->assertSame('bmc-community', $config->community);
    }

    public function testStoredBoolSettingsSelectTheirFormOption(): void
    {
        $definition = (new ProxmoxApiPollingMethod)->definition();

        foreach (['1' => true, '0' => false] as $option => $stored) {
            $values = $definition->formValues(['verify_ssl' => $stored]);

            $this->assertSame((string) $option, $values['verify_ssl']);
            $this->assertSame($stored, $definition->filterOverrides($values)['verify_ssl']);
        }

        $this->assertSame('', $definition->formValues([])['verify_ssl']); // the default
    }

    public function testProxmoxDefaultsAndToken(): void
    {
        $device = new Device(['hostname' => 'pve.example.com']);
        $method = new ProxmoxApiPollingMethod;

        $config = $this->config($method, $this->deviceMethod(PollingMethodType::ProxmoxApi, device: $device));
        $this->assertSame('pve.example.com', $config->hostname);
        $this->assertSame(8006, $config->port);
        $this->assertSame(10, $config->timeout);
        $this->assertTrue($config->verifySsl);
        $this->assertSame('', $config->tokenId);

        $config = $this->config($method, $this->deviceMethod(PollingMethodType::ProxmoxApi, [
            'hostname' => '192.0.2.10',
            'port' => 443,
            'verify_ssl' => true,
        ], [
            'token_id' => 'librenms@pve!monitoring',
            'token_secret' => 'abc123',
        ], $device));
        $this->assertSame('192.0.2.10', $config->hostname);
        $this->assertSame(443, $config->port);
        $this->assertTrue($config->verifySsl);
        $this->assertSame('librenms@pve!monitoring', $config->tokenId);
        $this->assertSame('abc123', $config->tokenSecret);
    }

    public function testDeviceUsesConfiguredMethodOrDefault(): void
    {
        $icmp = $this->deviceMethod(PollingMethodType::Icmp, ['ip_version' => 'ipv6']);
        $device = new Device(['hostname' => '192.0.2.1']);
        $device->setRelation('pollingMethods', new Collection([$icmp]));

        $this->assertTrue($device->polling()->isEnabled(PollingMethodType::Icmp));
        $this->assertSame('ipv6', $device->polling()->icmp()->ipVersion);

        $this->assertFalse($device->polling()->isEnabled(PollingMethodType::BmcIpmi));
        $ipmi = $device->polling()->get(PollingMethodType::BmcIpmi);
        $this->assertInstanceOf(IpmiConfig::class, $ipmi);
        $this->assertSame('192.0.2.1', $ipmi->hostname);
        $agent = $device->polling()->get(PollingMethodType::UnixAgent);
        $this->assertInstanceOf(UnixAgentConfig::class, $agent);
        $this->assertSame(6556, $agent->port);
    }

    public function testSnmpWithoutPollingMethodsUsesTheDefaults(): void
    {
        LibrenmsConfig::set('os.test-os.snmp.max_repeaters', 10);

        $device = new Device(['hostname' => '192.0.2.1', 'os' => 'test-os']);
        $device->setAttribute('community', 'legacy-community');
        $device->setAttribute('port', 1161);
        $device->setRelation('pollingMethods', new Collection);
        $device->setRelation('attribs', new Collection([
            new DeviceAttrib(['attrib_type' => 'snmp_max_oid', 'attrib_value' => '20']),
        ]));

        // legacy device fields and attribs are not used
        $config = $device->polling()->snmp();
        $this->assertNull($config->community);
        $this->assertSame((int) LibrenmsConfig::get('snmp.port'), $config->port);
        $this->assertSame((int) LibrenmsConfig::get('snmp.max_oid'), $config->maxOid);

        // os defaults still apply
        $this->assertSame(10, $config->maxRepeaters);
    }

    /**
     * @template T of PollingMethodConfig
     *
     * @param  PollingMethod<T>  $method
     * @return T
     */
    private function config(PollingMethod $method, DevicePollingMethod $deviceMethod): PollingMethodConfig
    {
        return $method->config($deviceMethod->device, $deviceMethod);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>|null  $secretData
     */
    private function deviceMethod(PollingMethodType $type, array $settings = [], ?array $secretData = null, ?Device $device = null): DevicePollingMethod
    {
        $deviceMethod = new DevicePollingMethod([
            'method_type' => $type,
            'enabled' => true,
            'affects_availability' => true,
            'settings' => $settings,
        ]);
        $deviceMethod->setRelation('device', $device ?? new Device(['hostname' => 'example.com']));
        $deviceMethod->setRelation('secret', $secretData === null ? null : new Secret([
            'secret_type' => match ($type) {
                PollingMethodType::Snmp => isset($secretData['community']) ? SecretType::SnmpCommunity : SecretType::SnmpV3,
                default => (new PollingMethodRegistry)->get($type)->secretTypes()[0],
            },
            'data' => $secretData,
        ]));

        return $deviceMethod;
    }
}
