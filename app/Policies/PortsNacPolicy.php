<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\PortsNac;
use App\Models\User;

class PortsNacPolicy
{
    use ChecksGlobalPermissions;

    public function __construct()
    {
        $this->globalPrefix = 'port';
    }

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
    public function view(User $user, ?PortsNac $portsNac = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $portsNac instanceof PortsNac || Permissions::canAccessDevice($portsNac->device_id, $user)
                || Permissions::canAccessPort($portsNac->port_id, $user));
    }

    public function update(User $user, PortsNac $portsNac): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $portsNac);
    }

    public function delete(User $user, PortsNac $portsNac): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $portsNac);
    }
}
