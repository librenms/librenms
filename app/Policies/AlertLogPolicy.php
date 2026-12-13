<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\AlertLog;
use App\Models\User;

class AlertLogPolicy
{
    use ChecksGlobalPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'viewAll')
            || $this->hasGlobalPermission($user, 'view', true);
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
    public function view(User $user, ?AlertLog $alertLog = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $alertLog instanceof AlertLog || Permissions::canAccessDevice($alertLog->device_id, $user));
    }
}
