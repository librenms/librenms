<?php

namespace App\Policies;

use App\Models\PortGroup;
use App\Models\User;

class PortGroupPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any port group.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll')
            || $this->hasGlobalPermission($user, 'create')
            || $this->hasGlobalPermission($user, 'update')
            || $this->hasGlobalPermission($user, 'delete');
    }

    public function manage(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create')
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
     * Determine whether the user can view the model: the same rule as the list, PortGroup::scopeHasAccess().
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?PortGroup $portGroup = null): bool
    {
        if (! $portGroup instanceof PortGroup) {
            return $this->viewAll($user) || $this->hasGlobalPermission($user, 'view', true);
        }

        return PortGroup::query()->hasAccess($user)->whereKey($portGroup->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the model: the update permission and view of the model.
     */
    public function update(User $user, ?PortGroup $portGroup = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $portGroup);
    }

    /**
     * Determine whether the user can delete the model: the delete permission and view of the model.
     */
    public function delete(User $user, ?PortGroup $portGroup = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $portGroup);
    }
}
