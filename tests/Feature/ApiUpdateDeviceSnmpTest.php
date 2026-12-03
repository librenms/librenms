<?php

/**
 * ApiUpdateDeviceSnmpTest.php
 *
 * Verifies that PATCH /devices/{device} applies the SNMP fields (snmp_disable, snmpver, community, ...)
 * to the SNMP polling method of the device, they are no longer device columns.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 LibreNMS
 */

namespace LibreNMS\Tests\Feature;

use App\Facades\Permissions;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Tests\DBTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;

final class ApiUpdateDeviceSnmpTest extends DBTestCase
{
    use DatabaseTransactions;

    /**
     * @return array{X-Auth-Token: string}
     */
    private function adminHeaders(): array
    {
        /** @var User $user */
        $user = User::factory()->admin()->create(['enabled' => 1]);

        return ['X-Auth-Token' => $user->createToken('test')->plainTextToken];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>|null  $headers
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function patchDevice(Device $device, array $fields, ?array $headers = null): \Illuminate\Testing\TestResponse
    {
        return $this->json('PATCH', "/api/v0/devices/{$device->device_id}", [
            'field' => array_keys($fields),
            'data' => array_values($fields),
        ], $headers ?? $this->adminHeaders());
    }

    private function snmpMethod(Device $device): ?DevicePollingMethod
    {
        return DevicePollingMethod::where('device_id', $device->device_id)
            ->where('method_type', PollingMethodType::Snmp)
            ->first();
    }

    /**
     * A device with an SNMP method and a community, or without any SNMP method (ICMP only).
     */
    private function deviceWithSnmp(?string $community = 'old-community'): Device
    {
        $device = Device::factory()->create();
        if ($community !== null) {
            $secret = Secret::create([
                'description' => 'test community ' . $device->device_id,
                'secret_type' => SecretType::SnmpCommunity,
                'data' => ['community' => $community],
            ]);
            DevicePollingMethod::factory()->create([
                'device_id' => $device->device_id,
                'secret_id' => $secret->id,
                'settings' => ['version' => 'v2c'],
            ]);
        }

        return $device;
    }

    public function testEnableSnmpOnIcmpOnlyDevice(): void
    {
        $device = $this->deviceWithSnmp(null);
        $before = $this->snmpMethod($device);
        $this->assertNull($before);

        $this->patchDevice($device, ['snmpver' => 'v1', 'community' => 'new-community', 'snmp_disable' => 0])
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $method = $this->snmpMethod($device);
        $this->assertNotNull($method);
        $this->assertTrue($method->enabled);
        $this->assertSame('v1', $method->settings['version']);
        $this->assertSame(['community' => 'new-community'], $method->secret->data);
        $this->assertSame(SecretType::SnmpCommunity, $method->secret->secret_type);

        $this->json('GET', "/api/v0/devices/{$device->device_id}", [], $this->adminHeaders())
            ->assertJsonPath('devices.0.snmp_disable', 0)
            ->assertJsonPath('devices.0.snmpver', 'v1')
            ->assertJsonPath('devices.0.community', 'new-community');
    }

    public function testEnableSnmpWithoutCredentialsIsRejected(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmp_disable' => 0])->assertStatus(422);

        $this->assertNull($this->snmpMethod($device));
    }

    public function testDisableSnmpKeepsTheMethod(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['snmp_disable' => 1])->assertOk();

        $method = $this->snmpMethod($device);
        $this->assertFalse($method->enabled);
        $this->assertSame(['community' => 'old-community'], $method->secret->data);
        $this->json('GET', "/api/v0/devices/{$device->device_id}", [], $this->adminHeaders())
            ->assertJsonPath('devices.0.snmp_disable', 1);

        $this->patchDevice($device, ['snmp_disable' => 0])->assertOk();
        $this->assertTrue($this->snmpMethod($device)->enabled);
    }

    public function testDisableSnmpOnIcmpOnlyDeviceIsANoOp(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmp_disable' => 1])->assertOk();

        $this->assertNull($this->snmpMethod($device));
    }

    public function testChangeCommunityKeepsSettingsAndAvailabilityFlag(): void
    {
        $device = $this->deviceWithSnmp();
        $method = $this->snmpMethod($device);
        $method->update(['settings' => ['version' => 'v2c', 'port' => 1161], 'affects_availability' => false]);

        $this->patchDevice($device, ['community' => 'changed'])->assertOk();

        $method = $this->snmpMethod($device);
        $this->assertSame(['community' => 'changed'], $method->secret->data);
        $this->assertSame(1161, $method->settings['port']);
        $this->assertFalse($method->affects_availability);
    }

    public function testChangeVersionKeepsTheSecret(): void
    {
        $device = $this->deviceWithSnmp();
        $secretId = $this->snmpMethod($device)->secret_id;

        $this->patchDevice($device, ['snmpver' => 'v1'])->assertOk();

        $method = $this->snmpMethod($device);
        $this->assertSame('v1', $method->settings['version']);
        $this->assertSame($secretId, $method->secret_id);
    }

    public function testSettingsAreUpdated(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['port' => 1161, 'transport' => 'tcp', 'timeout' => 3, 'retries' => 2])->assertOk();

        $settings = $this->snmpMethod($device)->settings;
        $this->assertSame(1161, $settings['port']);
        $this->assertSame('tcp', $settings['transport']);
        $this->assertEquals(3, $settings['timeout']);
        $this->assertSame(2, $settings['retries']);
    }

    public function testIdenticalCommunityReusesTheSecret(): void
    {
        $first = $this->deviceWithSnmp('shared-community');
        $second = $this->deviceWithSnmp(null);

        $this->patchDevice($second, ['snmpver' => 'v2c', 'community' => 'shared-community', 'snmp_disable' => 0])->assertOk();

        $this->assertSame($this->snmpMethod($first)->secret_id, $this->snmpMethod($second)->secret_id);
    }

    public function testSnmpV3Credentials(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, [
            'snmpver' => 'v3',
            'authlevel' => 'authPriv',
            'authname' => 'monitor',
            'authpass' => 'auth-password',
            'authalgo' => 'SHA',
            'cryptopass' => 'crypt-password',
            'cryptoalgo' => 'AES',
        ])->assertOk();

        $secret = $this->snmpMethod($device)->secret;
        $this->assertSame(SecretType::SnmpV3, $secret->secret_type);
        $this->assertSame('monitor', $secret->data['authname']);
        $this->assertSame('authPriv', $secret->data['authlevel']);
        $this->json('GET', "/api/v0/devices/{$device->device_id}", [], $this->adminHeaders())
            ->assertJsonPath('devices.0.snmpver', 'v3')
            ->assertJsonPath('devices.0.authname', 'monitor');
    }

    public function testSnmpFieldsAreAppliedWithOtherFields(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['purpose' => 'uplink', 'community' => 'combined'])->assertOk();

        $this->assertSame('uplink', $device->fresh()->purpose);
        $this->assertSame(['community' => 'combined'], $this->snmpMethod($device)->secret->data);
    }

    public function testSingleFieldForm(): void
    {
        $device = $this->deviceWithSnmp();

        $this->json('PATCH', "/api/v0/devices/{$device->device_id}", ['field' => 'community', 'data' => 'single'], $this->adminHeaders())
            ->assertOk();

        $this->assertSame(['community' => 'single'], $this->snmpMethod($device)->secret->data);
    }

    public function testSnmpFieldsRequireDeviceUpdatePermission(): void
    {
        $device = $this->deviceWithSnmp();
        /** @var User $user */
        $user = User::factory()->create(['enabled' => 1]);
        $token = $user->createToken('test')->plainTextToken;

        $this->patchDevice($device, ['community' => 'denied'], ['X-Auth-Token' => $token])->assertForbidden();

        $this->assertSame(['community' => 'old-community'], $this->snmpMethod($device)->secret->data);
    }

    /**
     * A user that may update the device only, as a device owner without the permission to create secrets.
     *
     * @param  list<Device>  $devices
     * @param  list<string>  $permissions  more than the device update permission
     * @return array{X-Auth-Token: string}
     */
    private function deviceOwnerHeaders(array $devices, array $permissions = []): array
    {
        /** @var User $user */
        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user->givePermissionTo(['device.update', ...$permissions]);
        foreach ($devices as $device) {
            $user->devicesOwned()->attach($device->device_id);
        }
        Permissions::invalidateCache();

        return ['X-Auth-Token' => $user->createToken('test')->plainTextToken];
    }

    public function testNewCredentialsRequireSecretCreatePermission(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['community' => 'denied'], $this->deviceOwnerHeaders([$device]))->assertForbidden();
        $this->assertSame(['community' => 'old-community'], $this->snmpMethod($device)->secret->data);
    }

    public function testNewCredentialsAreSavedForAUserWithSecretCreatePermission(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['community' => 'allowed'], $this->deviceOwnerHeaders([$device], ['secret.create']))->assertOk();

        $this->assertSame(['community' => 'allowed'], $this->snmpMethod($device)->secret->data);
    }

    public function testUserWithoutAccessToTheDeviceCanNotChangeIt(): void
    {
        $device = $this->deviceWithSnmp();
        $other = $this->deviceWithSnmp();

        $this->patchDevice($device, ['community' => 'denied'], $this->deviceOwnerHeaders([$other], ['secret.create']))->assertForbidden();

        $this->assertSame(['community' => 'old-community'], $this->snmpMethod($device)->secret->data);
    }

    public function testUserWithPermissionsEnablesSnmpOnAnIcmpOnlyDevice(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmpver' => 'v2c', 'community' => 'user-community', 'snmp_disable' => 0], $this->deviceOwnerHeaders([$device], ['secret.create']))->assertOk();

        $method = $this->snmpMethod($device);
        $this->assertTrue($method->enabled);
        $this->assertSame(['community' => 'user-community'], $method->secret->data);
    }

    public function testExistingSecretOfTheUserCanBeReusedWithoutCreatePermission(): void
    {
        $first = $this->deviceWithSnmp('own-community');
        $second = $this->deviceWithSnmp(null);

        $this->patchDevice($second, ['snmpver' => 'v2c', 'community' => 'own-community'], $this->deviceOwnerHeaders([$first, $second]))->assertOk();

        $this->assertSame($this->snmpMethod($first)->secret_id, $this->snmpMethod($second)->secret_id);
    }

    public function testSecretOfAnotherDeviceIsNotReusedOutsideTheAccessOfTheUser(): void
    {
        $other = $this->deviceWithSnmp('private-community');
        $device = $this->deviceWithSnmp(null);

        // not reused, so it is a new secret that this user may not create: no difference to a community nobody has
        $this->patchDevice($device, ['snmpver' => 'v2c', 'community' => 'private-community'], $this->deviceOwnerHeaders([$device]))->assertForbidden();
        $this->patchDevice($device, ['snmpver' => 'v2c', 'community' => 'unused-community'], $this->deviceOwnerHeaders([$device]))->assertForbidden();

        $this->assertNull($this->snmpMethod($device));
        $this->assertNotNull($this->snmpMethod($other));
    }

    private function deviceWithV3(): Device
    {
        $device = Device::factory()->create();
        $secret = Secret::create([
            'description' => 'test v3 ' . $device->device_id,
            'secret_type' => SecretType::SnmpV3,
            'data' => [
                'authname' => 'monitor',
                'authlevel' => 'authPriv',
                'authpass' => 'auth-password',
                'authalgo' => 'SHA',
                'cryptopass' => 'crypt-password',
                'cryptoalgo' => 'AES',
            ],
        ]);
        DevicePollingMethod::factory()->create(['device_id' => $device->device_id, 'secret_id' => $secret->id]);

        return $device;
    }

    public function testChangingOneV3CredentialKeepsTheOthers(): void
    {
        $device = $this->deviceWithV3();

        $this->patchDevice($device, ['authpass' => 'new-auth-password'])->assertOk();

        $data = $this->snmpMethod($device)->secret->data;
        $this->assertSame('new-auth-password', $data['authpass']);
        $this->assertSame('monitor', $data['authname']);
        $this->assertSame('authPriv', $data['authlevel']);
        $this->assertSame('SHA', $data['authalgo']);
        $this->assertSame('crypt-password', $data['cryptopass']);
        $this->assertSame('AES', $data['cryptoalgo']);
    }

    public function testChangingTheV3UserKeepsThePasswords(): void
    {
        $device = $this->deviceWithV3();

        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'other'])->assertOk();

        $data = $this->snmpMethod($device)->secret->data;
        $this->assertSame('other', $data['authname']);
        $this->assertSame('auth-password', $data['authpass']);
        $this->assertSame('crypt-password', $data['cryptopass']);
        $this->assertSame('authPriv', $data['authlevel']);
    }

    public function testSendingTheSameV3CredentialsKeepsTheSecret(): void
    {
        $device = $this->deviceWithV3();
        $secretId = $this->snmpMethod($device)->secret_id;

        $this->patchDevice($device, ['snmpver' => 'v3'])->assertOk();

        $this->assertSame($secretId, $this->snmpMethod($device)->secret_id);
    }

    public function testVersionOfOtherCredentialsIsRejected(): void
    {
        $community = $this->deviceWithSnmp();
        $v3 = $this->deviceWithV3();

        // without credentials of the other kind the version would be reported as saved, but not used
        $this->patchDevice($community, ['snmpver' => 'v3'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);
        $this->patchDevice($v3, ['snmpver' => 'v2c'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);

        $this->assertSame(SecretType::SnmpCommunity, $this->snmpMethod($community)->secret->secret_type);
        $this->assertSame(SecretType::SnmpV3, $this->snmpMethod($v3)->secret->secret_type);

        // with them it is a change of the kind of credentials
        $this->patchDevice($v3, ['snmpver' => 'v2c', 'community' => 'now-community'])->assertOk();
        $this->assertSame(SecretType::SnmpCommunity, $this->snmpMethod($v3)->secret->secret_type);
    }

    public function testUnknownVersionIsRejected(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['snmpver' => 'v4'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidSettings(): array
    {
        return [
            'port too high' => [['port' => 70000]],
            'port zero' => [['port' => 0]],
            'unknown transport' => [['transport' => 'carrier-pigeon']],
            'timeout too long' => [['timeout' => 600]],
            'too many retries' => [['retries' => 99]],
            'unknown port association mode' => [['port_association_mode' => 'bogus']],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRejected(array $fields): void
    {
        $device = $this->deviceWithSnmp();
        $settings = $this->snmpMethod($device)->settings;

        $this->patchDevice($device, $fields)->assertStatus(422);

        $this->assertSame($settings, $this->snmpMethod($device)->settings);
    }

    public function testPortAssociationModeGivenAsIdIsStoredAsName(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['port_association_mode' => 2])->assertOk();

        $this->assertSame('ifName', $this->snmpMethod($device)->settings['port_association_mode']);
    }

    public function testCommunitiesThatPhpComparesAsEqualAreNotTheSameSecret(): void
    {
        $first = $this->deviceWithSnmp('01234567');
        $second = $this->deviceWithSnmp(null);

        $this->patchDevice($second, ['snmpver' => 'v2c', 'community' => '1234567'])->assertOk();

        $this->assertSame(['community' => '1234567'], $this->snmpMethod($second)->secret->data);
        $this->assertNotSame($this->snmpMethod($first)->secret_id, $this->snmpMethod($second)->secret_id);
        $this->assertSame(['community' => '01234567'], $this->snmpMethod($first)->secret->data);
    }

    public function testSnmpV3AuthPrivWithoutPasswordsIsRejected(): void
    {
        $device = $this->deviceWithSnmp(null);
        $secrets = Secret::where('secret_type', SecretType::SnmpV3)->count();

        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'monitor', 'authlevel' => 'authPriv'])
            ->assertStatus(422)
            ->assertJsonStructure(['message' => ['authpass']]);

        $this->assertNull($this->snmpMethod($device));
        $this->assertSame($secrets, Secret::where('secret_type', SecretType::SnmpV3)->count());
    }

    public function testSnmpV3WithoutAuthenticationNeedsNoPasswords(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'monitor'])->assertOk();

        $data = $this->snmpMethod($device)->secret->data;
        $this->assertSame('monitor', $data['authname']);
        $this->assertSame('noAuthNoPriv', $data['authlevel']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidDisableValues(): array
    {
        return [
            'text' => ['maybe'],
            'null' => [null],
            'list' => [[1]],
            'number out of range' => [7],
            'empty string' => [''],
            'word true' => ['true'],
            'word no' => ['no'],
        ];
    }

    #[DataProvider('invalidDisableValues')]
    public function testInvalidSnmpDisableIsRejectedAndDoesNotEnableSnmp(mixed $value): void
    {
        $device = $this->deviceWithSnmp();
        $this->snmpMethod($device)->update(['enabled' => false]);

        $this->patchDevice($device, ['snmp_disable' => $value])->assertStatus(422)->assertJsonStructure(['message' => ['snmp_disable']]);

        $this->assertFalse($this->snmpMethod($device)->enabled);
    }

    public function testDisablingSnmpWithCredentialsOnADeviceWithoutTheMethodKeepsThem(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmp_disable' => 1, 'snmpver' => 'v2c', 'community' => 'later', 'port' => 1161])->assertOk();

        $method = $this->snmpMethod($device);
        $this->assertFalse($method->enabled);
        $this->assertSame(['community' => 'later'], $method->secret->data);
        $this->assertSame(1161, $method->settings['port']);

        $this->patchDevice($device, ['snmp_disable' => 0])->assertOk();
        $this->assertTrue($this->snmpMethod($device)->enabled);
    }

    public function testDisablingSnmpOnADeviceWithoutTheMethodStillChecksTheOtherFields(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmp_disable' => 1, 'snmpver' => 'v9'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);

        $this->assertNull($this->snmpMethod($device));
    }

    public function testCommunityAndV3FieldsAreNotMixed(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['community' => 'new', 'authname' => 'monitor'])->assertStatus(422)->assertJsonStructure(['message' => ['community']]);
        $this->patchDevice($device, ['snmpver' => 'v3', 'community' => 'replacement'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);
        $this->patchDevice($device, ['snmpver' => 'v2c', 'authname' => 'monitor'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);

        $this->assertSame(['community' => 'old-community'], $this->snmpMethod($device)->secret->data);
    }

    public function testChangingTheKindOfCredentialsNeedsTheVersion(): void
    {
        $community = $this->deviceWithSnmp();
        $v3 = $this->deviceWithV3();

        $this->patchDevice($community, ['authname' => 'monitor'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);
        $this->patchDevice($v3, ['community' => 'now-community'])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);

        $this->assertSame(SecretType::SnmpCommunity, $this->snmpMethod($community)->secret->secret_type);
        $this->assertSame(SecretType::SnmpV3, $this->snmpMethod($v3)->secret->secret_type);
    }

    public function testMethodWithoutCredentialsIsNotCreatedEvenWhenDisabled(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmp_disable' => 1, 'port' => 1161])->assertStatus(422)->assertJsonStructure(['message' => ['snmpver']]);

        $this->assertNull($this->snmpMethod($device));
    }

    public function testClearingThePrivacyPasswordDoesNotLowerTheLevel(): void
    {
        $device = $this->deviceWithV3();

        $this->patchDevice($device, ['cryptopass' => null])->assertStatus(422)->assertJsonStructure(['message' => ['cryptopass']]);

        $this->assertSame('authPriv', $this->snmpMethod($device)->secret->data['authlevel']);
        $this->assertSame('crypt-password', $this->snmpMethod($device)->secret->data['cryptopass']);
    }

    public function testLoweringTheLevelNeedsTheLevelAndDropsTheUnusedFields(): void
    {
        $device = $this->deviceWithV3();

        $this->patchDevice($device, ['authlevel' => 'authNoPriv'])->assertOk();
        $data = $this->snmpMethod($device)->secret->data;
        $this->assertSame('authNoPriv', $data['authlevel']);
        $this->assertSame('auth-password', $data['authpass']);
        $this->assertArrayNotHasKey('cryptopass', $data);

        $this->patchDevice($device, ['authlevel' => 'noAuthNoPriv'])->assertOk();
        $data = $this->snmpMethod($device)->secret->data;
        $this->assertSame('noAuthNoPriv', $data['authlevel']);
        $this->assertSame('monitor', $data['authname']);
        $this->assertArrayNotHasKey('authpass', $data);
    }

    public function testFieldsThatTheLevelDoesNotUseAreRejected(): void
    {
        $device = $this->deviceWithV3();
        $this->patchDevice($device, ['authlevel' => 'authNoPriv'])->assertOk();

        // the level stays as it is unless it is sent
        $this->patchDevice($device, ['cryptopass' => 'new-crypt-password'])->assertStatus(422)->assertJsonStructure(['message' => ['cryptopass']]);
        $this->patchDevice($device, ['authlevel' => 'noAuthNoPriv', 'authpass' => 'new-auth-password'])->assertStatus(422)->assertJsonStructure(['message' => ['authpass']]);

        $this->patchDevice($device, ['authlevel' => 'authPriv', 'cryptopass' => 'new-crypt-password'])->assertOk();
        $this->assertSame('authPriv', $this->snmpMethod($device)->secret->data['authlevel']);
    }

    public function testSnmpV3NeedsAUserAndAKnownLevel(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmpver' => 'v3', 'authpass' => 'auth-password'])->assertStatus(422)->assertJsonStructure(['message' => ['authname']]);
        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'monitor', 'authlevel' => 'bogus'])->assertStatus(422)->assertJsonStructure(['message' => ['authlevel']]);

        $this->assertNull($this->snmpMethod($device));
    }

    public function testPassphrasesAreAtLeastEightCharacters(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'monitor', 'authlevel' => 'authNoPriv', 'authpass' => 'short'])
            ->assertStatus(422)
            ->assertJsonStructure(['message' => ['authpass']]);

        $this->assertNull($this->snmpMethod($device));
    }

    public function testNewSnmpV3CredentialsTakeTheLevelOfThePasswords(): void
    {
        $device = $this->deviceWithSnmp(null);

        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'monitor', 'authpass' => 'auth-password'])->assertOk();

        $this->assertSame('authNoPriv', $this->snmpMethod($device)->secret->data['authlevel']);
    }

    public function testVersionSettingIsKeptForACommunityOnly(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['snmpver' => 'v1'])->assertOk();
        $this->assertSame('v1', $this->snmpMethod($device)->settings['version']);

        $this->patchDevice($device, ['snmpver' => 'v3', 'authname' => 'monitor'])->assertOk();
        $this->assertArrayNotHasKey('version', $this->snmpMethod($device)->settings);
    }

    public function testSnmpDisableTakesTheDocumentedForms(): void
    {
        $device = $this->deviceWithSnmp();

        foreach ([[1, false], ['1', false], [true, false], [0, true], ['0', true], [false, true]] as [$value, $enabled]) {
            $this->patchDevice($device, ['snmp_disable' => $value])->assertOk();
            $this->assertSame($enabled, $this->snmpMethod($device)->enabled, 'snmp_disable ' . var_export($value, true));
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidPortAssociationModes(): array
    {
        return [
            'fraction' => [2.9],
            'fraction as text' => ['2.9'],
            'unknown id' => [9],
            'unknown name' => ['bogus'],
            'list' => [[2]],
        ];
    }

    #[DataProvider('invalidPortAssociationModes')]
    public function testInvalidPortAssociationModeIsRejectedAndKeepsTheMode(mixed $mode): void
    {
        $device = $this->deviceWithSnmp();
        $settings = $this->snmpMethod($device)->settings;

        $this->patchDevice($device, ['port_association_mode' => $mode])->assertStatus(422)->assertJsonStructure(['message' => ['port_association_mode']]);

        $this->assertSame($settings, $this->snmpMethod($device)->settings);
    }

    public function testPortAssociationModeGivenAsIdTextIsStoredAsName(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['port_association_mode' => '3'])->assertOk();

        $this->assertSame('ifDescr', $this->snmpMethod($device)->settings['port_association_mode']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function v3Fields(): array
    {
        return [
            'authname' => ['authname'],
            'authlevel' => ['authlevel'],
            'authpass' => ['authpass'],
            'authalgo' => ['authalgo'],
            'cryptopass' => ['cryptopass'],
            'cryptoalgo' => ['cryptoalgo'],
        ];
    }

    #[DataProvider('v3Fields')]
    public function testListsAreRejectedInSnmpV3Fields(string $field): void
    {
        $device = $this->deviceWithSnmp(null);
        $secrets = Secret::where('secret_type', SecretType::SnmpV3)->count();
        $fields = ['snmpver' => 'v3', 'authname' => 'monitor', 'authlevel' => 'authPriv', 'authpass' => 'auth-password', 'cryptopass' => 'crypt-password'];
        $fields[$field] = ['a', 'b'];

        $this->patchDevice($device, $fields)->assertStatus(422)->assertJsonStructure(['message' => [$field]]);

        $this->assertNull($this->snmpMethod($device));
        $this->assertSame($secrets, Secret::where('secret_type', SecretType::SnmpV3)->count());
    }

    public function testListsAreRejectedAsACommunity(): void
    {
        $device = $this->deviceWithSnmp();

        $this->patchDevice($device, ['community' => ['a']])->assertStatus(422);

        $this->assertSame(['community' => 'old-community'], $this->snmpMethod($device)->secret->data);
    }

    public function testStoredV3SecretWithoutDefaultsIsReusedByAnOwnerWithoutCreatePermission(): void
    {
        // a secret saved by the web form can hold only the fields of its level
        $secret = Secret::create([
            'description' => 'stored v3 without defaults',
            'secret_type' => SecretType::SnmpV3,
            'data' => ['authname' => 'monitor', 'authlevel' => 'noAuthNoPriv'],
        ]);
        $first = $this->deviceWithSnmp(null);
        DevicePollingMethod::factory()->create(['device_id' => $first->device_id, 'secret_id' => $secret->id]);
        $second = $this->deviceWithSnmp(null);

        $this->patchDevice($second, ['snmpver' => 'v3', 'authname' => 'monitor'], $this->deviceOwnerHeaders([$first, $second]))->assertOk();

        $this->assertSame($secret->id, $this->snmpMethod($second)->secret_id);
    }

    public function testStoredV3SecretWithLeftoverFieldsOfAnotherLevelIsReused(): void
    {
        $secret = Secret::create([
            'description' => 'stored v3 with leftovers',
            'secret_type' => SecretType::SnmpV3,
            'data' => ['authname' => 'monitor', 'authlevel' => 'noAuthNoPriv', 'authpass' => 'left-over-pass', 'authalgo' => 'SHA', 'cryptoalgo' => 'DES'],
        ]);
        $first = $this->deviceWithSnmp(null);
        DevicePollingMethod::factory()->create(['device_id' => $first->device_id, 'secret_id' => $secret->id]);
        $second = $this->deviceWithSnmp(null);

        $this->patchDevice($second, ['snmpver' => 'v3', 'authname' => 'monitor', 'authlevel' => 'noAuthNoPriv'])->assertOk();

        $this->assertSame($secret->id, $this->snmpMethod($second)->secret_id);
    }

    public function testV3SecretsThatDifferInAUsedFieldAreNotShared(): void
    {
        $first = $this->deviceWithV3();
        $second = $this->deviceWithSnmp(null);

        $this->patchDevice($second, [
            'snmpver' => 'v3',
            'authname' => 'monitor',
            'authlevel' => 'authPriv',
            'authalgo' => 'SHA',
            'authpass' => 'auth-password',
            'cryptoalgo' => 'AES',
            'cryptopass' => 'other-crypt-password',
        ])->assertOk();

        $this->assertNotSame($this->snmpMethod($first)->secret_id, $this->snmpMethod($second)->secret_id);
    }

    private function breakSecretOf(Device $device): int
    {
        $id = $this->snmpMethod($device)->secret_id;
        DB::table('secrets')->where('id', $id)->update(['data' => 'not-decryptable']);

        return $id;
    }

    public function testCompleteV3ReplacementWorksWhenStoredSecretCanNotBeDecrypted(): void
    {
        $device = $this->deviceWithV3();
        $old = $this->breakSecretOf($device);

        $this->patchDevice($device, [
            'snmpver' => 'v3',
            'authname' => 'monitor',
            'authlevel' => 'authPriv',
            'authalgo' => 'SHA',
            'authpass' => 'new-auth-password',
            'cryptoalgo' => 'AES',
            'cryptopass' => 'new-crypt-password',
        ])->assertOk();

        $this->assertNotSame($old, $this->snmpMethod($device)->secret_id);
        $this->assertSame('new-auth-password', $this->snmpMethod($device)->secret->data['authpass']);
    }

    public function testPartialV3UpdateIsRejectedWhenStoredSecretCanNotBeDecrypted(): void
    {
        $device = $this->deviceWithV3();
        $old = $this->breakSecretOf($device);

        $this->patchDevice($device, ['snmpver' => 'v3', 'cryptopass' => 'new-crypt-password'])
            ->assertStatus(422)
            ->assertJsonStructure(['message' => ['snmpver']]);

        $this->assertSame($old, $this->snmpMethod($device)->secret_id);
    }
}
