<?php

namespace LibreNMS\Authentication;

use App\Facades\LibrenmsConfig;
use LibreNMS\Exceptions\InvalidAuthMechanismException;
use LibreNMS\Interfaces\Authentication\Authorizer;

class LegacyAuth
{
    protected static $_instance;
    private static array $configToClassMap = [
        'mysql' => MysqlAuthorizer::class,
        'active_directory' => ActiveDirectoryAuthorizer::class,
        'ldap' => LdapAuthorizer::class,
        'radius' => RadiusAuthorizer::class,
        'http-auth' => HttpAuthAuthorizer::class,
        'ad-authorization' => ADAuthorizationAuthorizer::class,
        'ldap-authorization' => LdapAuthorizationAuthorizer::class,
        'sso' => SSOAuthorizer::class,
    ];

    /**
     * Gets the authorizer based on the config
     *
     * @return Authorizer
     */
    public static function get()
    {
        if (! static::$_instance) {
            $class = self::getClass();
            static::$_instance = new $class;
        }

        return static::$_instance;
    }

    /**
     * The auth mechanism type.
     *
     * @return mixed
     */
    public static function getType()
    {
        return LibrenmsConfig::get('auth_mechanism');
    }

    /**
     * Get class for the given or current authentication type/mechanism
     *
     * @param  string  $type
     * @return string
     */
    public static function getClass($type = null)
    {
        $type ??= self::getType();

        if (! isset(self::$configToClassMap[$type])) {
            throw new InvalidAuthMechanismException($type);
        }

        return self::$configToClassMap[$type];
    }

    /**
     * Destroy the existing instance and get a new one - required for tests.
     *
     * @return Authorizer
     */
    public static function reset()
    {
        static::$_instance = null;

        return static::get();
    }
}
