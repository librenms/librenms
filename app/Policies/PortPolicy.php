<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Port;
use App\Models\User;

class PortPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any ports.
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
     * Determine whether the user can view the port.
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Port $port = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $port instanceof Port || Permissions::canAccessDevice($port->device_id, $user)
                || Permissions::canAccessPort($port, $user));
    }

    /**
     * Determine whether the user can update the port.
     */
    public function update(User $user, Port $port): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $port);
    }

    /**
     * Determine whether the user can delete the port.
     */
    public function delete(User $user, Port $port): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $port);
    }

    /**
     * Determine whether the user can restore the port.
     */
    public function restore(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'restore');
    }

    /**
     * Determine whether the user can permanently delete the port.
     */
    public function forceDelete(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'forceDelete');
    }
}
