<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\IsisAdjacency;
use App\Models\User;

class IsisAdjacencyPolicy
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
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?IsisAdjacency $isisAdjacency = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $isisAdjacency instanceof IsisAdjacency || Permissions::canAccessDevice($isisAdjacency->device_id, $user)
                || Permissions::canAccessPort($isisAdjacency->port_id, $user));
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, IsisAdjacency $isisAdjacency): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $isisAdjacency);
    }
}
