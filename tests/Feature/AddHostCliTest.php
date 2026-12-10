<?php

declare(strict_types=1);

/**
 * addhostCliTest.php
 *
 * Tests for lnms device:add cli tool
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link https://www.librenms.org
 *
 * @copyright  2020 Lars Elgtvedt Susaas
 * @author     Lars Elgtvedt Susaas
 */

namespace LibreNMS\Tests\Feature;

use App\Console\Commands\DeviceAdd;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Secret;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\DBTestCase;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Console\Tester\CommandTester;

#[TestDox('Add Host CLI')]
final class AddHostCliTest extends DBTestCase
{
    use DatabaseTransactions;

    /** @var string */
    private $hostName = 'testHost';

    #[TestDox('CLI SNMP v1')]
    public function testCLIsnmpV1(): void
    {
        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '-c' => 'community', '--v1' => true])
            ->assertExitCode(0)
            ->execute();

        $device = Device::findByHostname($this->hostName);
        $this->assertNotNull($device);

        $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
        $this->assertNotNull($snmpMethod);
        $secret = $snmpMethod->secret;
        $this->assertNotNull($secret);
        $this->assertSame(['community' => 'community'], $secret->data);
        $this->assertEquals('v1', $snmpMethod->settings['version']);

        $icmpMethod = $device->pollingMethod(PollingMethodType::Icmp);
        $this->assertNotNull($icmpMethod);
        $this->assertTrue($icmpMethod->enabled);
    }

    #[TestDox('CLI SNMP v2')]
    public function testCLIsnmpV2(): void
    {
        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '-c' => 'community', '--v2c' => true])
            ->assertExitCode(0)
            ->execute();

        $device = Device::findByHostname($this->hostName);
        $this->assertNotNull($device);

        $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
        $this->assertNotNull($snmpMethod);
        $secret = $snmpMethod->secret;
        $this->assertNotNull($secret);
        $this->assertSame(['community' => 'community'], $secret->data);
        $this->assertSame('v2c', $snmpMethod->settings['version']); // a given version is not tried as v1
    }

    #[TestDox('CLI SNMP v3 user and password')]
    public function testCLIsnmpV3UserAndPW(): void
    {
        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '-u' => 'SecName', '-A' => 'AuthPW', '-X' => 'PrivPW', '--v3' => true])
        ->assertExitCode(0)
        ->execute();

        $device = Device::findByHostname($this->hostName);
        $this->assertNotNull($device);

        $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
        $this->assertNotNull($snmpMethod);
        $secret = $snmpMethod->secret;
        $this->assertNotNull($secret);
        $this->assertSame(SecretType::SnmpV3, $secret->secret_type);
        $this->assertEquals('SecName', $secret->data['authname']);
        $this->assertEquals('AuthPW', $secret->data['authpass']);
        $this->assertEquals('PrivPW', $secret->data['cryptopass']);
    }

    public function testUsesAnExistingSecretById(): void
    {
        $this->setDefaultCredentials('v2c');
        $secret = Secret::factory()->create([
            'secret_type' => SecretType::SnmpCommunity,
            'data' => ['community' => 'shared'],
        ]);
        $secretCount = Secret::count();

        $this->artisan('device:add', [
            'device spec' => $this->hostName,
            '--force' => true,
            '--no-interaction' => true,
            '--v1' => true,
            '--secret' => (string) $secret->id,
        ])->assertSuccessful()->execute();

        $method = Device::findByHostname($this->hostName)->pollingMethod(PollingMethodType::Snmp);
        $this->assertSame($secret->id, $method->secret_id);
        $this->assertSame('v1', $method->settings['version']);
        $this->assertSame($secretCount, Secret::count());
    }

    public function testSelectsAnExistingV3SecretInteractively(): void
    {
        $communitySecret = $this->setDefaultCredentials('v2c')['v2c'];
        $secret = Secret::factory()->create([
            'secret_type' => SecretType::SnmpV3,
            'data' => ['authlevel' => 'noAuthNoPriv', 'authname' => 'shared'],
        ]);

        $command = $this->app->make(DeviceAdd::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs([(string) $secret->id]);
        $tester->execute([
            'device spec' => $this->hostName,
            '--force' => true,
            '--v3' => true,
            '--secret' => null,
        ]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString($secret->description, $tester->getDisplay());
        $this->assertStringNotContainsString($communitySecret->description, $tester->getDisplay());
        $method = Device::findByHostname($this->hostName)->pollingMethod(PollingMethodType::Snmp);
        $this->assertSame($secret->id, $method->secret_id);
        $this->assertSame('v3', SnmpConfig::version($method->secret->secret_type, $method->settings['version'] ?? null));
    }

    public function testRejectsAnExistingSecretForTheWrongSnmpVersion(): void
    {
        $secret = $this->setDefaultCredentials('v2c')['v2c'];

        $this->artisan('device:add', [
            'device spec' => $this->hostName,
            '--force' => true,
            '--v3' => true,
            '--secret' => (string) $secret->id,
        ])->expectsOutput(__('poller.snmp_version_secret_mismatch', ['version' => 'v3', 'type' => SecretType::SnmpV3->label()]))
            ->assertExitCode(1)
            ->execute();

        $this->assertNull(Device::findByHostname($this->hostName));
    }

    public function testRejectsAnExistingSecretForAnotherPollingMethod(): void
    {
        $secret = Secret::factory()->create(['secret_type' => SecretType::Ipmi]);

        $this->artisan('device:add', [
            'device spec' => $this->hostName,
            '--force' => true,
            '--secret' => (string) $secret->id,
        ])->expectsOutput(__('poller.credential_type_mismatch'))
            ->assertExitCode(1)
            ->execute();

        $this->assertNull(Device::findByHostname($this->hostName));
    }

    public function testPortAssociationMode(): void
    {
        $this->setDefaultCredentials('v1');

        $modes = ['ifIndex', 'ifName', 'ifDescr', 'ifAlias'];
        foreach ($modes as $mode) {
            $host = 'hostName' . $mode;
            $this->artisan('device:add', ['device spec' => $host, '--force' => true, '-p' => $mode, '--v1' => true])
                ->assertExitCode(0)
                ->execute();

            $device = Device::findByHostname($host);
            $this->assertNotNull($device);
            $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
            $this->assertNotNull($snmpMethod);

            // explicitly set values are stored, even when they match the default
            $this->assertEquals($mode, $snmpMethod->settings['port_association_mode'] ?? null, 'Wrong port association mode ' . $mode);
        }
    }

    #[TestDox('SNMP transport')]
    public function testSnmpTransport(): void
    {
        $this->setDefaultCredentials('v1');

        $modes = ['udp', 'udp6', 'tcp', 'tcp6'];
        foreach ($modes as $mode) {
            $host = 'hostName' . $mode;
            $this->artisan('device:add', ['device spec' => $host, '--force' => true, '-t' => $mode, '--v1' => true])
                ->assertExitCode(0)
                ->execute();

            $device = Device::findByHostname($host);
            $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);

            $this->assertEquals($mode, $snmpMethod->settings['transport'], 'Wrong snmp transport (udp/tcp) ipv4/ipv6');
        }

        // not given, so left to the default
        $this->artisan('device:add', ['device spec' => 'hostNameDefault', '--force' => true, '--v1' => true])
            ->assertExitCode(0)
            ->execute();
        $snmpMethod = Device::findByHostname('hostNameDefault')->pollingMethod(PollingMethodType::Snmp);
        $this->assertArrayNotHasKey('transport', $snmpMethod->settings ?? []);
    }

    #[TestDox('SNMP v3 auth protocol')]
    public function testSnmpV3AuthProtocol(): void
    {
        $modes = \LibreNMS\SNMPCapabilities::supportedAuthAlgorithms();
        foreach ($modes as $mode) {
            $host = 'hostName' . $mode;
            $this->artisan('device:add', ['device spec' => $host, '--force' => true, '-u' => 'SecName', '-a' => $mode, '--v3' => true])
                ->assertExitCode(0)
                ->execute();

            $device = Device::findByHostname($host);
            $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
            $this->assertEquals(strtoupper((string) $mode), $snmpMethod->secret->data['authalgo'], 'Wrong snmp v3 password algorithm');
        }
    }

    #[TestDox('SNMP v3 privacy protocol')]
    public function testSnmpV3PrivacyProtocol(): void
    {
        $modes = \LibreNMS\SNMPCapabilities::supportedCryptoAlgorithms();
        foreach ($modes as $mode) {
            $host = 'hostName' . $mode;
            $this->artisan('device:add', ['device spec' => $host, '--force' => true, '-u' => 'SecName', '-x' => $mode, '--v3' => true])
                ->assertExitCode(0)
                ->execute();

            $device = Device::findByHostname($host);
            $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
            $this->assertEquals(strtoupper((string) $mode), $snmpMethod->secret->data['cryptoalgo'], 'Wrong snmp v3 crypt algorithm');
        }
    }

    #[TestDox('CLI ping')]
    public function testCLIping(): void
    {
        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '-P' => true, '-o' => 'nameOfOS', '-w' => 'hardware', '-s' => 'System', '--v1' => true])
            ->assertExitCode(0)
            ->execute();

        $device = Device::findByHostname($this->hostName);
        $this->assertNotNull($device);

        $this->assertEquals('hardware', $device->hardware, 'Wrong hardware name');
        $this->assertEquals('nameOfOS', $device->os, 'Wrong os name');
        $this->assertEquals('system', $device->sysName, 'Wrong system name');

        $this->assertNull($device->pollingMethod(PollingMethodType::Snmp));
        $this->assertNotNull($device->pollingMethod(PollingMethodType::Icmp));
    }

    public function testExistingDevice(): void
    {
        // without credentials, a forced add uses the default credentials
        $secret = Secret::factory()->create(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => 'public']]);
        LibrenmsConfig::set('snmp.default_credentials', [$secret->id]);

        $this->artisan('device:add', ['device spec' => 'existing', '--force' => true])
            ->assertExitCode(0)
            ->execute();
        $this->artisan('device:add', ['device spec' => 'existing'])
            ->assertExitCode(3)
            ->execute();
    }

    #[TestDox('Explicit v3 credentials that match the defaults are kept')]
    public function testExplicitV3CredentialsMatchingTheDefaultsAreKept(): void
    {
        $this->setDefaultCredentials('v3');

        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '--v3' => true, '-u' => 'root'])
            ->assertExitCode(0)
            ->execute();

        $snmpMethod = Device::findByHostname($this->hostName)->pollingMethod(PollingMethodType::Snmp);
        $data = $snmpMethod->secret->data;
        $this->assertSame(SecretType::SnmpV3, $snmpMethod->secret->secret_type);
        $this->assertSame('root', $data['authname']);
        $this->assertSame('noAuthNoPriv', $data['authlevel']);
    }

    #[TestDox('v3 credentials without a version are v3')]
    public function testV3CredentialsWithoutVersion(): void
    {
        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '-u' => 'SecName', '-A' => 'AuthPW', '-a' => 'SHA'])
            ->assertExitCode(0)
            ->execute();

        $snmpMethod = Device::findByHostname($this->hostName)->pollingMethod(PollingMethodType::Snmp);
        $data = $snmpMethod->secret->data;
        $this->assertSame(SecretType::SnmpV3, $snmpMethod->secret->secret_type);
        $this->assertSame('SecName', $data['authname']);
        $this->assertSame('authNoPriv', $data['authlevel']);
        $this->assertSame('SHA', $data['authalgo']);
        $this->assertSame('AES', $data['cryptoalgo']); // default
    }

    #[TestDox('Only a version uses the default credentials for that version')]
    public function testVersionOnlyUsesDefaultCredentialsForThatVersion(): void
    {
        $secrets = $this->setDefaultCredentials('v3', 'v2c');

        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '--v1' => true])
            ->assertExitCode(0)
            ->execute();

        // a community is a v1 credential too
        $snmpMethod = Device::findByHostname($this->hostName)->pollingMethod(PollingMethodType::Snmp);
        $this->assertSame($secrets['v2c']->id, $snmpMethod->secret_id);
        $this->assertSame('v1', $snmpMethod->settings['version']);
    }

    #[TestDox('Only a version without default credentials for that version')]
    public function testVersionOnlyWithoutDefaultCredentials(): void
    {
        $this->setDefaultCredentials('v2c');

        $this->artisan('device:add', ['device spec' => $this->hostName, '--force' => true, '--v3' => true])
            ->expectsOutput(trans('exceptions.missing_secret', ['method' => PollingMethodType::Snmp->label()]))
            ->assertExitCode(1)
            ->execute();

        $this->assertNull(Device::findByHostname($this->hostName));
    }

    /**
     * Replace the default credentials with one for each SNMP version, in order. v1 and v2c are both communities.
     *
     * @return array<string, Secret>
     */
    private function setDefaultCredentials(string ...$versions): array
    {
        $secrets = [];
        foreach ($versions as $version) {
            $secrets[$version] = $version === 'v3'
                ? Secret::factory()->create(['secret_type' => SecretType::SnmpV3, 'data' => ['authlevel' => 'noAuthNoPriv', 'authname' => 'public-v3']])
                : Secret::factory()->create(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => "public-$version"]]);
        }
        LibrenmsConfig::set('snmp.default_credentials', array_values(array_map(fn (Secret $secret) => $secret->id, $secrets)));

        return $secrets;
    }
}
