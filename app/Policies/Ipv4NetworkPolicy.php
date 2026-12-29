<?php

namespace App\Policies;

use App\Models\Ipv4Network;
use App\Models\User;

class Ipv4NetworkPolicy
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
     * Determine whether the user can view the model: the same rule as the list, Ipv4Network::scopeHasAccess().
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?Ipv4Network $ipv4Network = null): bool
    {
        if (! $ipv4Network instanceof Ipv4Network) {
            return $this->viewAll($user) || $this->hasGlobalPermission($user, 'view', true);
        }

        return Ipv4Network::query()->hasAccess($user)->whereKey($ipv4Network->getKey())->exists();
    }
}
