<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\BgpPeer;
use App\Models\User;

class BgpPeerPolicy
{
    use ChecksGlobalPermissions;

    public function __construct()
    {
        $this->globalPrefix = 'routing';
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll')
            || $this->hasGlobalPermission($user, 'update');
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
    public function view(User $user, BgpPeer $bgpPeer): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && Permissions::canAccessDevice($bgpPeer->device_id, $user);
    }

    /**
     * Determine whether the user can update the model.
     * Without a model, only the global permission is checked.
     */
    public function update(User $user, ?BgpPeer $bgpPeer = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && (! $bgpPeer instanceof BgpPeer || Permissions::canAccessDevice($bgpPeer->device_id, $user));
    }
}
