<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Dashboard;
use App\Models\User;

class DashboardPolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any dashboard.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the dashboard.
     */
    public function view(User $user, Dashboard $dashboard): bool
    {
        return $dashboard->user_id == $user->user_id || $dashboard->access > 0;
    }

    /**
     * Determine whether the user can create dashboards.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the dashboard.
     */
    public function update(User $user, Dashboard $dashboard): bool
    {
        return $dashboard->user_id == $user->user_id
            || $dashboard->access > 2
            || ($dashboard->access > 1 && $this->hasGlobalPermission($user, 'update'));
    }

    /**
     * Determine whether the user can delete the dashboard.
     */
    public function delete(User $user, Dashboard $dashboard): bool
    {
        return $dashboard->user_id == $user->user_id
            || $this->hasGlobalPermission($user, 'delete');
    }

    /**
     * Determine whether the user can copy the dashboard.
     *
     * @param  Dashboard  $dashboard
     */
    public function copy(User $user, ?Dashboard $dashboard = null, int $target_user_id = 0): bool
    {
        return $this->hasGlobalPermission($user, 'copy')
            || ($dashboard instanceof Dashboard && $target_user_id && $user->user_id == $target_user_id && $this->view($user, $dashboard));
    }
}
