<?php

/**
 * ApiTokenAbilityEnforcementTest.php
 *
 * Verifies that Sanctum API token abilities (HTTP methods and resources)
 * are enforced as an additional restriction on top of the user's existing
 * RBAC permissions, and that pre-existing wildcard tokens are unaffected.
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

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\PersonalAccessToken;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Role;

final class ApiTokenAbilityEnforcementTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('user');
        Role::findOrCreate('global-read');
    }

    /**
     * @param  string[]  $abilities
     * @return array{Authorization: string}
     */
    private function tokenHeaders(User $user, array $abilities = ['*']): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test', $abilities)->plainTextToken];
    }

    public function testGetOnlyTokenAllowsReadsAndRejectsWrites(): void
    {
        $device = Device::factory()->create();
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        $headers = $this->tokenHeaders($admin, ['GET']);

        $this->json('GET', '/api/v0/devices', [], $headers)->assertOk();
        $this->json('POST', '/api/v0/devices', ['hostname' => 'new.example.test', 'version' => 'v1', 'community' => 'public', 'force_add' => true], $headers)->assertStatus(403);
        $this->json('PATCH', "/api/v0/devices/{$device->hostname}", ['field' => 'purpose', 'data' => 'changed'], $headers)->assertStatus(403);
        $this->json('PUT', "/api/v0/devices/{$device->hostname}/components", [], $headers)->assertStatus(403);
        $this->json('DELETE', "/api/v0/devices/{$device->hostname}", [], $headers)->assertStatus(403);

        $device->refresh();
        $this->assertNotEquals('changed', $device->purpose);
        $this->assertNotNull(Device::find($device->device_id));
    }

    public function testFullAccessTokenIsUnaffected(): void
    {
        $device = Device::factory()->create();
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        $headers = $this->tokenHeaders($admin, ['*']);

        $this->json('GET', '/api/v0/devices', [], $headers)->assertOk();
        $this->json('PATCH', "/api/v0/devices/{$device->hostname}", ['field' => 'purpose', 'data' => 'changed'], $headers)->assertOk();
        $this->json('DELETE', "/api/v0/devices/{$device->hostname}", [], $headers)->assertOk();
    }

    public function testPreExistingWildcardTokenContinuesWorkingAfterUpgrade(): void
    {
        // Simulates a token created before this feature existed (the sanctum migration
        // backfills exactly this ability set for every pre-existing token).
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        $device = Device::factory()->create();
        $legacyToken = PersonalAccessToken::find($admin->createToken('legacy', ['*'])->accessToken->id);
        $this->assertSame(['*'], $legacyToken->abilities);

        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('legacy-plain', ['*'])->plainTextToken];

        $this->json('DELETE', "/api/v0/devices/{$device->hostname}", [], $headers)->assertOk();
    }

    public function testGlobalReadUserTokenCanNeverWriteEvenWithFullTokenAbilities(): void
    {
        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('global-read');
        $device = Device::factory()->create();

        // The token itself claims full access; the user's own RBAC must still block writes.
        $headers = $this->tokenHeaders($user, ['*']);

        $this->json('GET', '/api/v0/devices', [], $headers)->assertOk();
        $this->json('PATCH', "/api/v0/devices/{$device->hostname}", ['field' => 'purpose', 'data' => 'changed'], $headers)->assertStatus(403);
        $this->json('POST', '/api/v0/devices', ['hostname' => 'blocked.example.test', 'version' => 'v1', 'community' => 'public'], $headers)->assertStatus(403);
    }

    public function testRestrictedUserTokenCannotExceedOwnersOwnPermissions(): void
    {
        // A non-admin, non-global-read user has no device.create permission by default,
        // so even a token with every HTTP method allowed cannot create a device.
        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');
        $headers = $this->tokenHeaders($user, ['*']);

        $this->json('POST', '/api/v0/devices', ['hostname' => 'blocked.example.test', 'version' => 'v1', 'community' => 'public'], $headers)->assertStatus(403);
    }

    public function testAdminCanCreateAReadOnlyTokenThroughTheSelfServiceEndpoint(): void
    {
        $admin = User::factory()->admin()->create(['enabled' => 1]);

        $response = $this->actingAs($admin)->post(route('api-access.store'), [
            'description' => 'Read-only token',
            'methods' => ['GET'],
        ]);

        $response->assertRedirect(route('api-access.index'));
        [$id] = explode('|', session('api_token_plain'), 2);
        $token = PersonalAccessToken::find($id);

        $this->assertSame(['GET'], $token->abilities);
    }

    public function testResourceScopedTokenIsLimitedToItsResourcesButUtilityRoutesStayOpen(): void
    {
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        Device::factory()->create();
        $headers = $this->tokenHeaders($admin, ['GET', 'resource:devices']);

        $this->json('GET', '/api/v0/devices', [], $headers)->assertOk();
        $this->json('GET', '/api/v0/bills', [], $headers)->assertStatus(403);
        // Utility endpoints are not gated by any Policy, so resource scoping does not block them.
        $this->json('GET', '/api/v0/ping', [], $headers)->assertOk();
    }

    public function testResetPreservesTheTokensExistingAbilitiesInsteadOfUpgradingToFullAccess(): void
    {
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        $original = $admin->createToken('scoped', ['GET']);
        $pat = $original->accessToken;

        $response = $this->actingAs($admin)->post(route('api-access.reset', $pat->id));
        $response->assertRedirect(route('api-access.index'));

        [$id] = explode('|', session('api_token_plain'), 2);
        $newToken = PersonalAccessToken::find($id);

        $this->assertSame(['GET'], $newToken->abilities);
    }

    public function testExpiredTokenIsRejectedByAuthenticationBeforeAbilitiesAreEvenChecked(): void
    {
        $admin = User::factory()->admin()->create(['enabled' => 1]);
        $plain = $admin->createToken('expired', ['*'], now()->subDay())->plainTextToken;

        $this->json('GET', '/api/v0/devices', [], ['Authorization' => "Bearer $plain"])->assertStatus(401);
    }

    public function testUserCannotModifyOrDeleteAnotherUsersToken(): void
    {
        $owner = User::factory()->create(['enabled' => 1]);
        $intruder = User::factory()->create(['enabled' => 1]);
        $intruder->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('api.access'));
        $pat = $owner->createToken('owner-token')->accessToken;

        $this->actingAs($intruder)->patchJson(route('api-access.update', $pat->id), ['description' => 'tampered'])->assertStatus(404);
        $this->actingAs($intruder)->delete(route('api-access.destroy', $pat->id))->assertStatus(404);

        $this->assertNotNull(PersonalAccessToken::find($pat->id));
        $this->assertNotSame('tampered', $pat->fresh()->name);
    }
}
