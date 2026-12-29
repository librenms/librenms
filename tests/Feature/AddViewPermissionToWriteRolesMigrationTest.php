<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class AddViewPermissionToWriteRolesMigrationTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testRolesThatUpdateOrDeleteGetTheViewPermission(): void
    {
        foreach (['sensor.update', 'port.delete', 'routing.view', 'dashboard.update', 'bill.viewAll'] as $permission) {
            Permission::findOrCreate($permission);
        }
        $editor = Role::findOrCreate('editor');
        $editor->givePermissionTo(['sensor.update', 'port.delete', 'routing.view', 'dashboard.update']);
        $reader = Role::findOrCreate('reader');
        $reader->givePermissionTo(['bill.viewAll']);

        $this->migration()->up();

        $this->assertSame(
            ['dashboard.update', 'port.delete', 'port.view', 'routing.view', 'sensor.update', 'sensor.view'],
            $editor->fresh()->permissions->pluck('name')->sort()->values()->all(),
            'dashboard has no view permission',
        );
        $this->assertSame(['bill.viewAll'], $reader->fresh()->permissions->pluck('name')->all());
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_10_015412_add_view_permission_to_roles_that_update_or_delete.php');
    }
}
