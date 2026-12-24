<?php

namespace App\Policies;

use App\Models\Location;
use App\Models\User;

class LocationPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any locations.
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
     * Determine whether the user can view the model: the same rule as the list, Location::scopeHasAccess().
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Location $location = null): bool
    {
        if (! $location instanceof Location) {
            return $this->viewAll($user) || $this->hasGlobalPermission($user, 'view', true);
        }

        return Location::query()->hasAccess($user)->whereKey($location->getKey())->exists();
    }

    /**
     * Determine whether the user can create locations.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the model: the update permission and view of the model.
     */
    public function update(User $user, ?Location $location = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $location);
    }

    /**
     * Determine whether the user can delete the model: the delete permission and view of the model.
     */
    public function delete(User $user, ?Location $location = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $location);
    }
}
