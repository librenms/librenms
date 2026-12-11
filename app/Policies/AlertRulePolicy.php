<?php

namespace App\Policies;

use App\Models\AlertRule;
use App\Models\User;

class AlertRulePolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll')
            || $this->hasGlobalPermission($user, 'create')
            || $this->hasGlobalPermission($user, 'update')
            || $this->hasGlobalPermission($user, 'delete');
    }

    /**
     * Determine whether the user can view all models.
     */
    public function viewAll(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'viewAll');
    }

    /**
     * Determine whether the user can view the model: the same rule as the list, AlertRule::scopeHasAccess().
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?AlertRule $alertRule = null): bool
    {
        if (! $alertRule instanceof AlertRule) {
            return $this->viewAll($user) || $this->hasGlobalPermission($user, 'view', true);
        }

        return AlertRule::query()->hasAccess($user)->whereKey($alertRule->id)->exists();
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, ?AlertRule $alertRule = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $alertRule);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ?AlertRule $alertRule = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $alertRule);
    }
}
