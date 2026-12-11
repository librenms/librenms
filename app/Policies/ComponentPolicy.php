<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Component;
use App\Models\User;

class ComponentPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any models.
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
     * Determine whether the user can view the model.
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Component $component = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $component instanceof Component || Permissions::canAccessDevice($component->device_id, $user));
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the model.
     * Without a component, whether the user can update the ones they can view.
     */
    public function update(User $user, ?Component $component = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $component);
    }

    /**
     * Determine whether the user can delete the model.
     * Without a component, whether the user can delete the ones they can view.
     */
    public function delete(User $user, ?Component $component = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $component);
    }
}
