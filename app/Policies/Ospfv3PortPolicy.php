<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Ospfv3Port;
use App\Models\User;

class Ospfv3PortPolicy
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
    public function view(User $user, ?Ospfv3Port $ospfv3Port = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $ospfv3Port instanceof Ospfv3Port || Permissions::canAccessDevice($ospfv3Port->device_id, $user));
    }
}
