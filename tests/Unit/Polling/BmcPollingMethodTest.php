<?php

namespace LibreNMS\Tests\Unit\Polling;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\BmcSnmp;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Polling\Method\Config\BmcConfig;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\Methods\BmcPollingMethod;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Polling\Secrets\Data\SnmpCommunitySecretData;
use LibreNMS\Polling\Secrets\Data\SnmpV3SecretData;
use LibreNMS\Tests\TestCase;
use Mockery;

final class BmcPollingMethodTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]); // secret data is encrypted
    }

    public function testDefaultsPreferTheIpmiHost(): void
    {
        $device = new Device(['hostname' => 'host.example.com']);
        $device->setRelation('pollingMethods', new Collection([
            new DevicePollingMethod(['method_type' => PollingMethodType::BmcIpmi, 'settings' => ['hostname' => 'bmc.example.com']]),
        ]));

        $this->assertSame('bmc.example.com', (new BmcPollingMethod)->defaults($device)['hostname']);
    }

    public function testDefaultsFallBackToDeviceHostname(): void
    {
        $method = new BmcPollingMethod;

        $this->assertSame('host.example.com', $method->defaults(new Device(['hostname' => 'host.example.com']))['hostname']);
        $this->assertSame('', $method->defaults()['hostname']);
    }

    public function testDefaultsIgnoreEmptyIpmiSettings(): void
    {
        $device = new Device(['hostname' => 'host.example.com']);
        $device->setRelation('pollingMethods', new Collection([
            new DevicePollingMethod(['method_type' => PollingMethodType::BmcIpmi, 'settings' => []]),
        ]));

        $this->assertSame('host.example.com', (new BmcPollingMethod)->defaults($device)['hostname']);
    }

    public function testBmcSnmpUsesTheConfigCredential(): void
    {
        $device = $this->device(snmpSecret: ['community' => 'host-community']);
        $bmc = new DevicePollingMethod(['method_type' => PollingMethodType::BmcSnmp]);
        $bmc->setRelation('secret', new Secret(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => 'persisted-bmc-community']]));
        $device->setRelation('pollingMethods', $device->pollingMethods->push($bmc));

        $target = BmcSnmp::device($device, $this->bmcConfig('candidate-community'));
        $config = (new SnmpPollingMethod)->config($target, $target->pollingMethod(PollingMethodType::Snmp));

        $this->assertSame('candidate-community', $config->community);
    }

    public function testBmcSnmpBuildsTheV3CredentialFromTheConfig(): void
    {
        $config = $this->bmcConfigFromSecret(new SnmpV3SecretData(authname: 'candidate-user', authlevel: 'noAuthNoPriv'));
        $secret = BmcSnmp::secret($config);

        $this->assertNotNull($secret);
        $this->assertSame(SecretType::SnmpV3, $secret->secret_type);
        $this->assertSame('candidate-user', $secret->data['authname']);
    }

    public function testConfigUsesTheHostSnmpSettings(): void
    {
        $device = $this->device(['port' => 1161], ['community' => 'host-community']);

        $config = (new BmcPollingMethod)->config($device, new DevicePollingMethod(['method_type' => PollingMethodType::BmcSnmp]));

        $this->assertSame('host.example.com', $config->hostname);
        $this->assertSame('v2c', $config->version);
        $this->assertSame(1161, $config->port);
        $this->assertSame('host-community', $config->community);
    }

    public function testConfigPrefersTheBmcHostnameAndSecret(): void
    {
        $device = $this->device(['port' => 1161], ['community' => 'host-community']);
        $bmc = new DevicePollingMethod(['method_type' => PollingMethodType::BmcSnmp, 'settings' => ['hostname' => 'idrac.example.com']]);
        $bmc->setRelation('secret', new Secret(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => 'bmc-community']]));

        $config = (new BmcPollingMethod)->config($device, $bmc);

        $this->assertSame('idrac.example.com', $config->hostname);
        $this->assertSame(1161, $config->port); // the host's SNMP settings
        $this->assertSame('bmc-community', $config->community); // the BMC's credential
    }

    public function testProbeDetectsTheBmcOs(): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')
            ->withArgs(fn (string $target, array $oids) => $target === 'idrac.example.com' && $oids === ['SNMPv2-MIB::sysDescr.0'])
            ->once()
            ->andReturn(new RawSnmpResponse('SNMPv2-MIB::sysDescr.0 = Dell Out-of-band SNMP Agent for Remote Access Controller', '', 0));
        $backend->shouldReceive('get')
            ->withArgs(fn (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) => $oids === ['SNMPv2-MIB::sysObjectID.0']
                && $options->oidFormat === SnmpOidOutput::Numeric)
            ->once()
            ->andReturn(new RawSnmpResponse('SNMPv2-MIB::sysObjectID.0 = .1.3.6.1.4.1.674.10892.5.1.1.1', '', 0));

        $result = new BmcPollingMethod($backend)->probe($this->device(), $this->bmcConfig());

        $this->assertTrue($result->isSuccess());
        $this->assertSame('drac', $result->stat('bmc_os'));
        $this->assertSame('Dell Out-of-band SNMP Agent for Remote Access Controller', $result->stat('sysDescr'));
        $this->assertSame('.1.3.6.1.4.1.674.10892.5.1.1.1', $result->stat('sysObjectID'));
    }

    public function testProbeFailsWithoutAReply(): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->once()->andReturn(new RawSnmpResponse('', 'Timeout: No Response from idrac.example.com', 1));

        $result = new BmcPollingMethod($backend)->probe($this->device(), $this->bmcConfig());

        $this->assertFalse($result->isSuccess());
        $this->assertNotEmpty($result->errorMessage());
    }

    /**
     * A device with an enabled SNMP method, the BMC method uses its settings and credential.
     *
     * @param  array<string, mixed>  $snmpSettings
     * @param  array<string, mixed>|null  $snmpSecret
     */
    private function device(array $snmpSettings = [], ?array $snmpSecret = null): Device
    {
        $snmp = new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => $snmpSettings]);
        if ($snmpSecret !== null) {
            $snmp->setRelation('secret', new Secret(['secret_type' => SecretType::SnmpCommunity, 'data' => $snmpSecret]));
        }

        $device = new Device(['hostname' => 'host.example.com']);
        $device->setRelation('pollingMethods', new Collection([$snmp]));

        return $device;
    }

    private function bmcConfig(string $community = 'shared'): BmcConfig
    {
        return $this->bmcConfigFromSecret(new SnmpCommunitySecretData(community: $community));
    }

    private function bmcConfigFromSecret(SnmpCommunitySecretData|SnmpV3SecretData $secret): BmcConfig
    {
        $base = SnmpConfig::make((new SnmpPollingMethod)->defaults(), $secret);

        return new BmcConfig(
            hostname: 'idrac.example.com',
            version: $base->version,
            community: $base->community,
            authname: $base->authname,
            authpass: $base->authpass,
            authlevel: $base->authlevel,
            authalgo: $base->authalgo,
            cryptopass: $base->cryptopass,
            cryptoalgo: $base->cryptoalgo,
            transport: $base->transport,
            port: $base->port,
            context: $base->context,
            timeout: $base->timeout,
            retries: $base->retries,
            maxRepeaters: $base->maxRepeaters,
            maxOid: $base->maxOid,
            bulk: $base->bulk,
            portAssociationMode: $base->portAssociationMode,
        );
    }
}
