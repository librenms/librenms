<?php

declare(strict_types=1);

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\Loadbalancer;
use App\Models\User;

class LoadbalancerPolicy
{
    use ChecksGlobalPermissions;

    public function __construct()
    {
        $this->globalPrefix = 'device';
    }

    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll');
    }

    public function viewAll(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'viewAll');
    }

    public function view(User $user, ?Loadbalancer $loadbalancer = null): bool
    {
        if ($this->hasGlobalPermission($user, 'viewAll')) {
            return true;
        }

        return $this->hasGlobalPermission($user, 'view', true)
            && (! $loadbalancer instanceof Loadbalancer || Permissions::canAccessDevice($loadbalancer->device_id, $user));
    }
}
