<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\UcdDiskio;
use App\Models\User;

class UcdDiskioPolicy
{
    use ChecksGlobalPermissions;

    public function __construct()
    {
        $this->globalPrefix = 'diskio';
    }

    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true);
    }

    public function viewAll(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'viewAll');
    }

    /**
     * Determine whether the user can view the model.
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?UcdDiskio $ucdDiskio = null): bool
    {
        return $this->viewAll($user)
            || ($this->hasGlobalPermission($user, 'view', true)
                && (! $ucdDiskio instanceof UcdDiskio || Permissions::canAccessDevice($ucdDiskio->device_id, $user)));
    }
}
