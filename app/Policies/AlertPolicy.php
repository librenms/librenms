<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Alert;
use App\Models\User;

class AlertPolicy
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
    public function view(User $user, ?Alert $alert = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $alert instanceof Alert || Permissions::canAccessDevice($alert->device_id, $user));
    }

    public function detail(User $user, Alert $alert): bool
    {
        return $this->hasGlobalPermission($user, 'detail')
            && ($user->can('viewAll', \App\Models\Device::class) || Permissions::canAccessDevice($alert->device_id, $user));
    }

    /**
     * Determine whether the user can update the model.
     * Without a model, whether the user can update the ones they can view.
     */
    public function update(User $user, ?Alert $alert = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $alert);
    }

    /**
     * Determine whether the user can delete the model.
     * Without a model, whether the user can delete the ones they can view.
     */
    public function delete(User $user, ?Alert $alert = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $alert);
    }
}
