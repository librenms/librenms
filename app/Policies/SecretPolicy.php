<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Secret;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SecretPolicy
{
    use HandlesAuthorization;
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view')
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
     * Determine whether the user can view the model.
     */
    public function view(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view');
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
    public function update(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'update');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ?Secret $secret = null): bool
    {
        if ($secret instanceof Secret && $secret->isInUse()) {
            return false;
        }

        return $this->hasGlobalPermission($user, 'delete');
    }

    /**
     * Determine whether the user can unmask the secret data.
     */
    public function unmask(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'unmask');
    }
}
