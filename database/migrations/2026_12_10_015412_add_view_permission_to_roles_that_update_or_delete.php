<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** @var list<string> permission groups that have a view permission */
    private array $groupsWithView = [
        'alert', 'alert-rule', 'alert-schedule', 'alert-template', 'alert-transport', 'application', 'bill',
        'component', 'custom-map', 'device', 'device-group', 'location', 'mempool', 'poller', 'port',
        'port-group', 'processor', 'role', 'routing', 'sensor', 'secret', 'service', 'service-template',
        'settings', 'ssl-certificate', 'storage', 'syslog', 'user', 'vminfo', 'wireless-sensor', 'worker',
    ];

    /**
     * Updating or deleting an item now requires permission to view it. Give the group's view permission
     * to every role that can update or delete in that group, so existing roles keep working.
     */
    public function up(): void
    {
        foreach ($this->groupsWithView as $group) {
            $writeIds = DB::table('permissions')
                ->whereIn('name', ["$group.update", "$group.delete"])
                ->where('guard_name', 'web')
                ->pluck('id');

            $roleIds = DB::table('role_has_permissions')
                ->whereIn('permission_id', $writeIds)
                ->distinct()
                ->pluck('role_id');

            if ($roleIds->isEmpty()) {
                continue;
            }

            DB::table('permissions')->insertOrIgnore([
                'name' => "$group.view",
                'guard_name' => 'web',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
            $viewId = DB::table('permissions')->where('name', "$group.view")->where('guard_name', 'web')->value('id');

            DB::table('role_has_permissions')->insertOrIgnore(
                $roleIds->map(fn ($roleId): array => ['permission_id' => $viewId, 'role_id' => $roleId])->all()
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
