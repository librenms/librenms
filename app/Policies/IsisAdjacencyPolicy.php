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
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        // The list (viewAny + the hasPortAccess scope) returns every adjacency to a routing-view user who
        // also holds port.viewAll, so view() grants those same rows. Routing view permission is still
        // required first, so a port.viewAll user with no routing permission is denied here as in the list.
        return $this->hasGlobalPermission($user, 'view', true)
            && (Gate::forUser($user)->allows('viewAll', Port::class)
                || Permissions::canAccessDevice($isisAdjacency->device_id, $user)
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
