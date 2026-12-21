<?php

namespace LibreNMS\Authentication;

use App\Facades\LibrenmsConfig;
use LibreNMS\Exceptions\AuthenticationException;

class HttpAuthAuthorizer extends MysqlAuthorizer
{
    protected static bool $HAS_AUTH_USERMANAGEMENT = true;
    protected static bool $CAN_UPDATE_USER = true;
    protected static bool $CAN_UPDATE_PASSWORDS = false;
    protected static bool $AUTH_IS_EXTERNAL = true;

    public function authenticate($credentials): bool
    {
        if (isset($credentials['username']) && $this->userExists($credentials['username'])) {
            return true;
        }

        throw new AuthenticationException('No matching user found and http_auth_guest is not set');
    }

    public function userExists($username, $throw_exception = false): bool
    {
        if (parent::userExists($username)) {
            return true;
        }

        return LibrenmsConfig::get('http_auth_guest') && parent::userExists(LibrenmsConfig::get('http_auth_guest'));
    }

    public function getUserid($username)
    {
        $user_id = parent::getUserid($username);

        if ($user_id) {
            return $user_id;
        }

        if (LibrenmsConfig::get('http_auth_guest')) {
            return parent::getUserid(LibrenmsConfig::get('http_auth_guest'));
        }

        return -1;
    }
}
