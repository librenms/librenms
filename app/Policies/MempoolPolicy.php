<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Mempool;
use App\Models\User;

class MempoolPolicy
{
    use ChecksGlobalPermissions;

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
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Mempool $mempool = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $mempool instanceof Mempool || Permissions::canAccessDevice($mempool->device_id, $user));
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Mempool $mempool): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $mempool);
    }
}
