<?php

namespace App\Policies;

use App\Models\DeviceGroup;
use App\Models\User;

class DeviceGroupPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any device group.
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
     * Determine whether the user can view the model: the same rule as the list, DeviceGroup::scopeHasAccess().
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?DeviceGroup $deviceGroup = null): bool
    {
        if (! $deviceGroup instanceof DeviceGroup) {
            return $this->viewAll($user) || $this->hasGlobalPermission($user, 'view', true);
        }

        return DeviceGroup::query()->hasAccess($user)->whereKey($deviceGroup->getKey())->exists();
    }

    /**
     * Determine whether the user can create device groups.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the model: the update permission and view of the model.
     */
    public function update(User $user, ?DeviceGroup $deviceGroup = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $deviceGroup);
    }

    /**
     * Determine whether the user can delete the model: the delete permission and view of the model.
     */
    public function delete(User $user, ?DeviceGroup $deviceGroup = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $deviceGroup);
    }
}
