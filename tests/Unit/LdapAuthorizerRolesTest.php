<?php

declare(strict_types=1);

namespace LibreNMS\Authentication {
    function ldap_search(...$args)
    {
        $fake = \LibreNMS\Tests\Unit\LdapAuthorizerRolesTest::$search;

        return $fake ? $fake(...$args) : \ldap_search(...$args);
    }

    function ldap_get_entries($connection, $result)
    {
        return \LibreNMS\Tests\Unit\LdapAuthorizerRolesTest::$search ? $result : \ldap_get_entries($connection, $result);
    }
}

namespace LibreNMS\Tests\Unit {
    use App\Facades\LibrenmsConfig;
    use LDAP\Connection;
    use LibreNMS\Authentication\LdapAuthorizer;
    use LibreNMS\Tests\TestCase;

    final class LdapAuthorizerRolesTest extends TestCase
    {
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

        public function testRolesResolveWhenServerOnlyReturnsCnOnRequest(): void
        {
            // Some servers (e.g. Kanidm) treat cn as a virtual attribute and leave it out of '*'
            self::$search = function ($connection, $base, $filter, array $attributes = []): array {
                $entry = ['dn' => 'spn=admins@example.com,dc=example,dc=com', 'name' => ['count' => 1, 0 => 'admins']];
                if (in_array('cn', $attributes, true)) {
                    $entry['cn'] = ['count' => 1, 0 => 'admins'];
                }

                return ['count' => 1, 0 => $entry];
            };

            $authorizer = new class extends LdapAuthorizer
            {
                protected function getLdapConnection($skip_bind = false): ?Connection
                {
                    return null;
                }
            };

            $this->assertSame(['admin'], array_values($authorizer->getRoles('alice')));
        }
    }
}
