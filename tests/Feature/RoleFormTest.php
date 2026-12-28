<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class RoleFormTest extends TestCase
{
    use RefreshDatabase;

    public function testRiskyPermissionsAreMarked(): void
    {
        $user = User::factory()->admin()->create(['enabled' => true]);

        $this->actingAs($user)
            ->get(route('roles.create'))
            ->assertOk()
            ->assertSee(__('permissions.alert-template.update.label'))
            ->assertSee(__('permissions.rbac.risky'))
            ->assertSee(__('permissions.alert-template.update.risk'))
            ->assertSee(__('permissions.sensor.view.label'))
            ->assertDontSee('permissions.sensor');
    }

    public function testUpdateAndDeleteAddTheirViewPermission(): void
    {
        $user = User::factory()->admin()->create(['enabled' => true]);

        $this->actingAs($user)
            ->post(route('roles.store'), ['name' => 'editor', 'permissions' => ['sensor.update', 'port.delete', 'dashboard.update']])
            ->assertRedirect(route('roles.index'));

        $permissions = Role::findByName('editor')->permissions->pluck('name')->sort()->values()->all();
        $this->assertSame(['dashboard.update', 'port.delete', 'port.view', 'sensor.update', 'sensor.view'], $permissions);
    }
}
