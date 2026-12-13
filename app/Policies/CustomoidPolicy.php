<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Customoid;
use App\Models\User;

class CustomoidPolicy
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
    public function view(User $user, ?Customoid $customoid = null): bool
    {
        return $this->viewAll($user)
            || ($this->hasGlobalPermission($user, 'view', true)
                && (! $customoid instanceof Customoid || Permissions::canAccessDevice($customoid->device_id, $user)));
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
     */
    public function update(User $user, Customoid $customoid): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $customoid);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Customoid $customoid): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $customoid);
    }
}
