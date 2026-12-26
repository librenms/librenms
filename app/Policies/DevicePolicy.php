<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Device;
use App\Models\User;

class DevicePolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any devices.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll')
            || $this->hasGlobalPermission($user, 'create')
            || $this->hasGlobalPermission($user, 'update')
            || $this->hasGlobalPermission($user, 'delete');
    }

    /**
     * Determine whether the user can view all models.
     */
    public function viewAll(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'viewAll');
    }

    /**
     * Determine whether the user can view the device.
     *
     * Without a device, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Device $device = null): bool
    {
        if ($user->can('global-read')) {
            return true;
        }

        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $device instanceof Device || Permissions::canAccessDevice($device, $user));
    }

    /**
     * Determine whether the user can create devices.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the device.
     * Without a device, whether the user can update the ones they can view.
     */
    public function update(User $user, ?Device $device = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $device);
    }

    /**
     * Determine whether the user can delete the device.
     * Without a device, whether the user can delete the ones they can view.
     */
    public function delete(User $user, ?Device $device = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $device);
    }

    /**
     * Determine whether the user can debug the device (capture snmpwalk, polling and discovery output).
     * Without a device, whether the user can debug the ones they can view.
     */
    public function debug(User $user, ?Device $device = null): bool
    {
        return $this->hasGlobalPermission($user, 'debug')
            && $this->view($user, $device);
    }

    /**
     * Determine whether the user can view configuration backups for the device.
     */
    public function configBackupView(User $user, Device $device): bool
    {
        return $user->checkPermissionTo('config-backup.view') // avoid can to skip Gate::before check
            && $this->view($user, $device);
    }

    /**
     * Determine whether the user can trigger a configuration backup for the device.
     */
    public function configBackupRefresh(User $user, Device $device): bool
    {
        return $user->can('config-backup.refresh')
            && $this->view($user, $device);
    }

    /**
     * Determine whether the user can update device notes.
     */
    public function updateNotes(User $user, Device $device): bool
    {
        return $this->hasGlobalPermission($user, 'updateNotes')
            && $this->view($user, $device);
    }
}
