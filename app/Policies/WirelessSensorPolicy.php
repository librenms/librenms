<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\User;
use App\Models\WirelessSensor;

class WirelessSensorPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll')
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
     * Determine whether the user can view the model.
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?WirelessSensor $wirelessSensor = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $wirelessSensor instanceof WirelessSensor || Permissions::canAccessDevice($wirelessSensor->device_id, $user));
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, WirelessSensor $wirelessSensor): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $wirelessSensor);
    }
}
