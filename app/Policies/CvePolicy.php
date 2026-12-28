<?php

namespace App\Policies;

use App\Models\Cve;
use App\Models\User;

class CvePolicy
{
    /**
     * View the list of vulnerabilities. Rows are scoped to the user's
     * accessible devices by Cve::scopeHasAccess, so this only checks the
     * feature permission. Admin and global-read are granted by Gate::before.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('vulnerability.view');
    }

    /**
     * View a single CVE: requires the permission and access to at least one
     * of the devices it affects, matching the index scope.
     */
    public function view(User $user, Cve $cve): bool
    {
        return $user->can('vulnerability.view')
            && $cve->devices()->hasAccess($user)->exists();
    }
}
