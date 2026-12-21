<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Auth;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class GateOrderingTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testAdminShortCircuitsGateWithoutQueryingPermissions(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->load('roles');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', Port::class));
        $this->assertTrue(Gate::forUser($admin)->allows('device.create'));
        $this->assertFalse(Gate::forUser($admin)->allows('demo'));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $queries);
    }

    public function testGlobalReadAllowsViewAbilitiesAndDelegatesWriteChecks(): void
    {
        $user = User::factory()->create();
        $user->assignRole('global-read');

        $this->assertTrue(Gate::forUser($user)->allows('viewAny', Port::class));
        $this->assertTrue(Gate::forUser($user)->allows('viewAll', Device::class));
        $this->assertTrue(Gate::forUser($user)->allows('routing.view'));
        $this->assertFalse(Gate::forUser($user)->allows('device.create'));
        $this->assertFalse(Gate::forUser($user)->allows('update', Device::class));
    }

    public function testRegularUserHonorsDirectPermissionsAndPolicyChecks(): void
    {
        $user = User::factory()->create();
        $device = Device::factory()->create();

        Permission::findOrCreate('device.create');
        Permission::findOrCreate('device.view');
        $user->givePermissionTo(['device.create', 'device.view']);

        $this->assertTrue(Gate::forUser($user)->allows('device.create'));
        $this->assertTrue(Gate::forUser($user)->allows('device.create', $device));
        $this->assertTrue(Gate::forUser($user)->allows('create', Device::class));
        $this->assertFalse(Gate::forUser($user)->allows('device.delete'));
        $this->assertFalse(Gate::forUser($user)->allows('view', $device));

        $user->devicesOwned()->attach($device);
        \App\Facades\Permissions::invalidateCache();
        $this->assertTrue(Gate::forUser($user)->allows('view', $device));
    }

    public function testDemoAbilityChecksDemoRoleDirectly(): void
    {
        Role::findOrCreate('demo');
        $demoAdmin = User::factory()->admin()->create();
        $demoAdmin->assignRole('demo');
        $demoAdmin->load('roles');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->assertTrue(Gate::forUser($demoAdmin)->allows('demo'));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $queries);
    }
}
