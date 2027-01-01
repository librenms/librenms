<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Validations;

use App\Facades\LibrenmsConfig;
use App\Models\Notification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use LibreNMS\Authentication\LegacyAuth;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Validations\Configuration\CheckAuthLevels;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthLevelsTest extends DBTestCase
{
    use DatabaseTransactions;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/librenms_auth_levels_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        LibrenmsConfig::invalidateCache();
        LegacyAuth::reset();

        parent::tearDown();
    }

    /**
     * @param  array<string, int|string>  $map
     * @param  list<string>  $commands
     */
    #[DataProvider('ssoLevelMapProvider')]
    public function testSsoFixKeepsAccess(?int $staticLevel, array $map, array $commands): void
    {
        $this->ssoLevelMap($staticLevel, $map);
        LibrenmsConfig::set('sso.static_roles', ['csr']); // not in use before the fix
        $before = $this->ssoRoles(['admins', 'readers', 'other']);

        $result = new CheckAuthLevels()->validate();
        $this->assertSame($commands, $result->getFix());
        $this->assertTrue($result->hasFixer());
        $this->assertTrue(new CheckAuthLevels()->fix());

        $this->assertFalse(new CheckAuthLevels()->enabled());
        $this->assertSame($before, $this->ssoRoles(['admins', 'readers', 'other']));

        // later changes to the levels have no effect
        LibrenmsConfig::set('sso.static_level', 10);
        $this->assertSame($before, $this->ssoRoles(['admins', 'readers', 'other']));
    }

    /**
     * @return array<string, array{?int, array<string, int|string>, list<string>}>
     */
    public static function ssoLevelMapProvider(): array
    {
        return [
            'groups only' => [null, ['admins' => 10, 'readers' => 5], [
                'lnms config:set sso.group_role_map \'{"admins":{"roles":["admin"]},"readers":{"roles":["global-read"]}}\'',
                "lnms config:set sso.static_roles '[]'",
            ]],
            'static level and groups without a level' => [5, ['admins' => 0, 'readers' => '10'], [
                "lnms config:set sso.group_role_map '[]'",
                'lnms config:set sso.static_roles \'["global-read"]\'',
            ]],
        ];
    }

    public function testSsoFixAddsStaticRoleToGroupRoles(): void
    {
        $this->ssoLevelMap(1, ['admins' => 10]);

        $this->assertTrue(new CheckAuthLevels()->fix());

        $this->assertSame(['admins' => ['user', 'admin'], 'other' => ['user']], $this->ssoRoles(['admins', 'other']));
    }

    public function testSsoMapWithUnknownLevelIsNotConverted(): void
    {
        $this->ssoLevelMap(1, ['admins' => 10, 'blocked' => 7]);

        $result = new CheckAuthLevels()->validate();

        $this->assertSame(['sso.group_level_map: blocked = 7'], $result->getList());
        $this->assertEmpty($result->getFix());
        $this->assertFalse($result->hasFixer());
        $this->assertFalse(new CheckAuthLevels()->fix());
        $this->assertSame(['blocked' => []], $this->ssoRoles(['blocked']));
    }

    public function testNewSettingInConfigPhpIsFixedByHand(): void
    {
        file_put_contents("$this->tempDir/config.php", "<?php\n\$config['radius']['default_roles'] = [];\n");
        LibrenmsConfig::set('install_dir', $this->tempDir);
        LibrenmsConfig::set('auth_mechanism', 'radius');
        LibrenmsConfig::set('radius.default_level', 10);

        $result = new CheckAuthLevels()->validate();

        $this->assertSame([
            'Add these lines to the end of config.php:',
            "  \$config['radius']['default_roles'] = ['admin'];",
        ], $result->getFix());
        $this->assertFalse($result->hasFixer());
        $this->assertFalse(new CheckAuthLevels()->fix());
    }

    public function testGroupFixKeepsOtherGroups(): void
    {
        LibrenmsConfig::set('auth_mechanism', 'ldap');
        LibrenmsConfig::set('auth_ldap_groups', ['ops' => ['level' => 5], 'custom' => ['level' => 10, 'roles' => ['csr']]]);

        $this->assertTrue(new CheckAuthLevels()->fix());

        $this->assertSame(['global-read'], LibrenmsConfig::get('auth_ldap_groups.ops.roles'));
        $this->assertSame(['csr'], LibrenmsConfig::get('auth_ldap_groups.custom.roles'));
        $this->assertFalse(new CheckAuthLevels()->enabled());
    }

    public function testSuggestedCommandIsAcceptedWithUnknownLevel(): void
    {
        LibrenmsConfig::set('auth_mechanism', 'ldap');
        LibrenmsConfig::set('auth_ldap_groups', ['admins' => ['level' => 10], 'old' => ['level' => 7]]);
        $json = '{"admins":{"level":10,"roles":["admin"]},"old":{"level":7}}';

        $this->assertSame(["lnms config:set --ignore-checks auth_ldap_groups '$json'"], new CheckAuthLevels()->validate()->getFix());

        $this->artisan('config:set', ['--ignore-checks' => true, 'setting' => 'auth_ldap_groups', 'value' => $json])->assertExitCode(0);
        $this->assertFalse(new CheckAuthLevels()->enabled());
    }

    public function testConfigPhpIsFixedByHand(): void
    {
        file_put_contents("$this->tempDir/config.php", "<?php\n\$config['auth_ad_groups']['Bob\'s team']['level'] = 10;\n");
        LibrenmsConfig::set('install_dir', $this->tempDir);
        LibrenmsConfig::set('auth_mechanism', 'active_directory');
        LibrenmsConfig::set('auth_ad_groups', ["Bob's team" => ['level' => 10]]);

        $result = new CheckAuthLevels()->validate();

        $this->assertSame([
            'Add these lines to the end of config.php:',
            "  \$config['auth_ad_groups']['Bob\\'s team']['roles'] = ['admin'];",
        ], $result->getFix());
        $this->assertFalse($result->hasFixer());
        $this->assertFalse(new CheckAuthLevels()->fix());
    }

    public function testSsoLevelAttributeIsReportedWithoutFixer(): void
    {
        LibrenmsConfig::set('auth_mechanism', 'sso');
        LibrenmsConfig::set('sso.group_strategy', 'attribute');
        LibrenmsConfig::set('sso.level_attr', 'level');

        $result = new CheckAuthLevels()->validate();

        $this->assertSame(['sso.level_attr'], $result->getList());
        $this->assertFalse($result->hasFixer());
    }

    public function testUnusedAndDefaultLevelsAreIgnored(): void
    {
        LibrenmsConfig::set('auth_mechanism', 'mysql');
        LibrenmsConfig::set('auth_ldap_groups', ['ops' => ['level' => 5]]);
        $this->assertFalse(new CheckAuthLevels()->enabled());

        LibrenmsConfig::set('auth_mechanism', 'radius');
        $this->assertFalse(new CheckAuthLevels()->enabled());
    }

    public function testNotificationIsPostedOnceAndRemovedWhenFixed(): void
    {
        $notifications = Notification::query()->where('title', 'Switch user levels to roles');
        LibrenmsConfig::set('auth_mechanism', 'radius');
        LibrenmsConfig::set('radius.default_level', 10);

        CheckAuthLevels::notify();
        CheckAuthLevels::notify();
        $this->assertSame(1, $notifications->count());

        new CheckAuthLevels()->fix();
        CheckAuthLevels::notify();
        $this->assertSame(0, $notifications->count());
    }

    /**
     * @param  array<string, int|string>  $map
     */
    private function ssoLevelMap(?int $staticLevel, array $map): void
    {
        LibrenmsConfig::set('auth_mechanism', 'sso');
        LibrenmsConfig::set('sso.mode', 'env');
        LibrenmsConfig::set('sso.group_strategy', 'map');
        LibrenmsConfig::set('sso.group_attr', 'member');
        LibrenmsConfig::set('sso.group_delimiter', ';');
        LibrenmsConfig::set('sso.static_level', $staticLevel);
        LibrenmsConfig::set('sso.group_level_map', $map);
        LegacyAuth::reset();
    }

    /**
     * @param  list<string>  $groups
     * @return array<string, string[]|false>
     */
    private function ssoRoles(array $groups): array
    {
        $roles = [];
        foreach ($groups as $group) {
            $_SERVER['member'] = $group;
            $roles[$group] = LegacyAuth::get()->getRoles('');
        }
        unset($_SERVER['member']);

        return $roles;
    }
}
