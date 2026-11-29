<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\IsisAdjacency;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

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
     */
    public function view(User $user, IsisAdjacency $isisAdjacency): bool
    {
        // The list scope (hasPortAccess) returns every adjacency to a port.viewAll holder,
        // so view() must grant the same rows or show/relationship links would 403 what the list shows.
        if ($this->hasGlobalPermission($user, 'viewAll') || Gate::forUser($user)->allows('viewAll', Port::class)) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (Permissions::canAccessDevice($isisAdjacency->device_id, $user)
                || Permissions::canAccessPort($isisAdjacency->port_id, $user));
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, IsisAdjacency $isisAdjacency): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && Permissions::canAccessPort($isisAdjacency->port_id, $user);
    }
}
