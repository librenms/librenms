<?php

namespace App\Policies;

use App\Facades\Permissions;
use App\Models\SslCertificate;
use App\Models\User;

class SslCertificatePolicy
{
    use ChecksGlobalPermissions;

    /**
     * Determine whether the user can view any SSL certificates.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'view', true)
            || $this->hasGlobalPermission($user, 'viewAll')
            || $this->hasGlobalPermission($user, 'create')
            || $this->hasGlobalPermission($user, 'delete');
    }

    /**
     * Determine whether the user can view all SSL certificates.
     */
    public function viewAll(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'viewAll');
    }

    /**
     * Determine whether the user can view the certificate: on a device they can reach, or not on a device.
     *
     * Without a model, whether the user can view the ones they can reach (used by list scopes).
     */
    public function view(User $user, ?SslCertificate $sslCertificate = null): bool
    {
        return $this->viewAll($user)
            || ($this->hasGlobalPermission($user, 'view', true)
                && ($sslCertificate?->device_id === null || Permissions::canAccessDevice($sslCertificate->device_id, $user)));
    }

    /**
     * Determine whether the user can create SSL certificates.
     */
    public function create(User $user): bool
    {
        return $this->hasGlobalPermission($user, 'create');
    }

    /**
     * Determine whether the user can update the model: the update permission and view of the model.
     */
    public function update(User $user, ?SslCertificate $sslCertificate = null): bool
    {
        return $this->hasGlobalPermission($user, 'update')
            && $this->view($user, $sslCertificate);
    }

    /**
     * Determine whether the user can delete the model: the delete permission and view of the model.
     */
    public function delete(User $user, ?SslCertificate $sslCertificate = null): bool
    {
        return $this->hasGlobalPermission($user, 'delete')
            && $this->view($user, $sslCertificate);
    }
}
