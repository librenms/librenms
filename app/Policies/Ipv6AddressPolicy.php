<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Ipv6Address;
use App\Models\User;

class Ipv6AddressPolicy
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
     */
    public function view(User $user, ?Ipv6Address $ipv6Address = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $ipv6Address instanceof Ipv6Address || Permissions::canAccessPort($ipv6Address->port_id, $user)
                || ($ipv6Address->port !== null && Permissions::canAccessDevice($ipv6Address->port->device_id, $user)));
    }
}
