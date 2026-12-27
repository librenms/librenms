<?php

namespace App\Policies;

use App\Models\Ipv6Network;
use App\Models\User;

class Ipv6NetworkPolicy
{
    use ChecksGlobalPermissions;

    public function __construct()
    {
        $this->globalPrefix = 'port';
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
     * Determine whether the user can view the model: the same rule as the list, Ipv6Network::scopeHasAccess().
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Ipv6Network $ipv6Network = null): bool
    {
        if (! $ipv6Network instanceof Ipv6Network) {
            return $this->viewAll($user) || $this->hasGlobalPermission($user, 'view', true);
        }

        return Ipv6Network::query()->hasAccess($user)->whereKey($ipv6Network->getKey())->exists();
    }
}
