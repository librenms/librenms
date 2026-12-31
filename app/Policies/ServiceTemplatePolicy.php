<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ServiceTemplate;
use App\Models\User;

class ServiceTemplatePolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any service templates.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view')
            || $this->hasGlobalPermission($user, 'create')
            || $this->hasGlobalPermission($user, 'update')
            || $this->hasGlobalPermission($user, 'delete');
    }

    /**
     * Determine whether the user can view the service template.
     */
    public function view(User $user, ServiceTemplate $template): bool
    {
        return $this->hasGlobalPermission($user, 'view');
    }

    /**
     * Determine whether the user can create service templates.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the service template.
     */
    public function update(User $user, ?ServiceTemplate $template = null): bool
    {
        return $this->hasGlobalPermission($user, 'update');
    }

    /**
     * Determine whether the user can delete the service template.
     */
    public function delete(User $user, ServiceTemplate $template): bool
    {
        return $this->hasGlobalPermission($user, 'delete');
    }
}
