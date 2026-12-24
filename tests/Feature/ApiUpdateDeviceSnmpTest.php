<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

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

    private function deviceWithSecret(Secret $secret): Device
    {
        $device = Device::factory()->create();
        DevicePollingMethod::factory()->create([
            'device_id' => $device->device_id,
            'secret_id' => $secret->id,
            'settings' => ['port' => 1161],
        ]);

        return $device;
    }

    private function communitySecret(string $community = 'public'): Secret
    {
        return Secret::factory()->create(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => $community]]);
    }

    private function snmpMethod(Device $device): DevicePollingMethod
    {
        $method = $device->refresh()->pollingMethod(PollingMethodType::Snmp);
        $this->assertInstanceOf(DevicePollingMethod::class, $method);

        return $method;
    }

    public function testUpdatesSecretOnlyUsedByThisDevice(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", ['field' => 'community', 'data' => 'changed'], $this->adminHeaders())
            ->assertStatus(200);

        $this->assertSame($secret->id, $this->snmpMethod($device)->secret_id);
        $this->assertSame(['community' => 'changed'], $secret->refresh()->data);
    }

    public function testCreatesSecretWhenSharedWithAnotherDevice(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);
        $other = $this->deviceWithSecret($secret);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", ['field' => 'community', 'data' => 'changed'], $this->adminHeaders())
            ->assertStatus(200);

        $newSecret = $this->snmpMethod($device)->secret;
        $this->assertNotSame($secret->id, $newSecret?->id);
        $this->assertSame(['community' => 'changed'], $newSecret?->data);
        $this->assertSame(['community' => 'public'], $secret->refresh()->data);
        $this->assertSame($secret->id, $this->snmpMethod($other)->secret_id);
    }

    public function testCreatesSecretWhenItIsADefaultCredential(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);
        LibrenmsConfig::set('snmp.default_credentials', [$secret->id]);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", ['field' => 'community', 'data' => 'changed'], $this->adminHeaders())
            ->assertStatus(200);

        $this->assertNotSame($secret->id, $this->snmpMethod($device)->secret_id);
        $this->assertSame(['community' => 'public'], $secret->refresh()->data);
    }

    public function testChangesToV3WithNewSecret(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", [
            'field' => ['snmpver', 'authlevel', 'authname', 'authpass', 'authalgo'],
            'data' => ['v3', 'authNoPriv', 'v3user', 'authPassword', 'SHA'],
        ], $this->adminHeaders())->assertStatus(200);

        $newSecret = $this->snmpMethod($device)->secret;
        $this->assertSame(SecretType::SnmpV3, $newSecret?->secret_type);
        $this->assertSame('v3user', $newSecret->data['authname']);
        $this->assertSame('authPassword', $newSecret->data['authpass']);
        $this->assertSame('SHA', $newSecret->data['authalgo']);
        $this->assertSame(['community' => 'public'], $secret->refresh()->data);
    }

    public function testUpdatesSettingsAndDeviceFieldsTogether(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", [
            'field' => ['snmpver', 'transport', 'port_association_mode', 'snmp_disable', 'purpose', 'location'],
            'data' => ['v1', 'tcp', 2, 1, 'core router', 'Datacenter 1'],
        ], $this->adminHeaders())->assertStatus(200);

        $method = $this->snmpMethod($device);
        $this->assertFalse($method->enabled);
        $this->assertEquals(['port' => 1161, 'version' => 'v1', 'transport' => 'tcp', 'port_association_mode' => 'ifName'], $method->settings);
        $this->assertSame($secret->id, $method->secret_id);
        $this->assertSame('core router', $device->purpose);
        $this->assertSame('Datacenter 1', $device->location?->location);
    }

    public function testRejectsIncompleteCredentials(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", [
            'field' => ['snmpver', 'purpose', 'location'],
            'data' => ['v3', 'changed', 'Invalid SNMP location'],
        ], $this->adminHeaders())->assertStatus(422)->assertJsonPath('status', 'error');

        $this->assertSame($secret->id, $this->snmpMethod($device)->secret_id);
        $this->assertNotSame('changed', $device->purpose);
        $this->assertDatabaseMissing('locations', ['location' => 'Invalid SNMP location']);
    }

    public function testRequiresSecretPermission(): void
    {
        $secret = $this->communitySecret();
        $device = $this->deviceWithSecret($secret);

        Role::findOrCreate('user');
        Permission::findOrCreate('device.update');
        /** @var User $user */
        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');
        $user->givePermissionTo('device.update');
        $user->devicesOwned()->attach($device->device_id);

        $this->json('PATCH', "/api/v0/devices/$device->device_id", ['field' => 'community', 'data' => 'changed'], ['X-Auth-Token' => $user->createToken('test')->plainTextToken])
            ->assertStatus(403);

        $this->assertSame(['community' => 'public'], $secret->refresh()->data);
    }
}
