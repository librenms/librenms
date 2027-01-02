<?php

declare(strict_types=1);

namespace LibreNMS\Authentication {
    use LDAP\Result;

    /**
     * @param  array<int, string>  $attributes
     * @return array<int|string, mixed>|Result|false
     */
    function ldap_search(mixed $ldap, string $base, string $filter, array $attributes = []): array|Result|false
    {
        $fake = \LibreNMS\Tests\Unit\LdapAuthorizerRolesTest::$search;

        return $fake instanceof \Closure ? $fake($attributes) : \ldap_search($ldap, $base, $filter, $attributes);
    }

    /**
     * @return array<int|string, mixed>|false
     */
    function ldap_get_entries(mixed $ldap, mixed $result): array|false
    {
        return is_array($result) ? $result : \ldap_get_entries($ldap, $result);
    }
}

namespace LibreNMS\Tests\Unit {
    use App\Facades\LibrenmsConfig;
    use LDAP\Connection;
    use LibreNMS\Authentication\LdapAuthorizer;
    use LibreNMS\Tests\TestCase;

    final class LdapAuthorizerRolesTest extends TestCase
    {
        /** @var (\Closure(array<int, string>): array<int|string, mixed>)|null */
        public static ?\Closure $search = null;

        protected function setUp(): void
        {
            parent::setUp();

            if (! function_exists('ldap_escape')) {
                $this->markTestSkipped('LDAP extension is not available.');
            }

            LibrenmsConfig::set('auth_ldap_groups', [
                'admins' => ['roles' => ['admin']],
                'readers' => ['roles' => ['global-read']],
            ]);
            LibrenmsConfig::set('auth_ldap_groupbase', 'dc=example,dc=com');
            LibrenmsConfig::set('auth_ldap_groupmemberattr', 'member');
            LibrenmsConfig::set('auth_ldap_userdn', true);
            LibrenmsConfig::set('auth_ldap_prefix', 'uid=');
            LibrenmsConfig::set('auth_ldap_suffix', ',dc=example,dc=com');
        }

        protected function tearDown(): void
        {
            self::$search = null;
            parent::tearDown();
        }

        /**
         * Some servers (e.g. Kanidm) treat cn as a virtual attribute and leave it out of '*'.
         */
        public function testRolesResolveWhenServerOnlyReturnsCnOnRequest(): void
        {
            self::$search = function (array $attributes): array {
                $entry = ['dn' => 'spn=admins@example.com,dc=example,dc=com', 'name' => ['count' => 1, 0 => 'admins']];
                if (in_array('cn', $attributes, true)) {
                    $entry['cn'] = ['count' => 1, 0 => 'admins'];
                }

                return ['count' => 1, 0 => $entry];
            };

            $authorizer = new class extends LdapAuthorizer
            {
                protected function getLdapConnection(mixed $skip_bind = false): ?Connection
                {
                    return null;
                }
            };

            $this->assertSame(['admin'], array_values($authorizer->getRoles('alice')));
        }
    }
}
