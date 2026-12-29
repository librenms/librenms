<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Eventlog;
use App\Models\User;

class EventlogPolicy
{
    use ChecksGlobalPermissions;

    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll');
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
    public function view(User $user, ?Eventlog $eventLog = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $eventLog instanceof Eventlog || Permissions::canAccessDevice($eventLog->device_id, $user));
    }

    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }
}
