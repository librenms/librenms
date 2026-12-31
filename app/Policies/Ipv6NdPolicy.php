<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Ipv6Nd;
use App\Models\User;

class Ipv6NdPolicy
{
    use ChecksGlobalPermissions;

    public function __construct()
    {
        $this->globalPrefix = 'port';
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll');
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
    public function view(User $user, ?Ipv6Nd $ipv6Nd = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $ipv6Nd instanceof Ipv6Nd || Permissions::canAccessDevice($ipv6Nd->device_id, $user)
                || Permissions::canAccessPort($ipv6Nd->port_id, $user));
    }
}
