<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Validations;

use App\Facades\LibrenmsConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Configuration\CheckDeprecatedSettings;

final class DeprecatedSettingsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testDisabledWithoutDeprecatedSettings(): void
    {
        $this->assertFalse(new CheckDeprecatedSettings()->enabled());
    }

    public function testRenamedSettingInDatabase(): void
    {
        LibrenmsConfig::persist('discovery_modules.toner', true);

        $result = new CheckDeprecatedSettings()->validate();

        $this->assertSame(ValidationResult::WARNING, $result->getStatus());
        $this->assertSame(['discovery_modules.toner'], $result->getList());
        $this->assertSame([
            'Rename discovery_modules.toner to discovery_modules.printer-supplies:',
            "  lnms config:set discovery_modules.printer-supplies 'true'",
            '  lnms config:set discovery_modules.toner',
        ], $result->getFix());
    }

    public function testOldOxidizedGroupsAreConvertedToDatabaseSetting(): void
    {
        LibrenmsConfig::persist('oxidized.group', [
            'sysname' => [['regex' => '/^lon-sw/', 'group' => 'london']],
            'os' => [['match' => 'edgeos', 'value' => 'café']],
        ]);
        $expected = [
            'sysName' => [['regex' => '/^lon-sw/', 'value' => 'london']],
            'os' => [['match' => 'edgeos', 'value' => 'café']],
        ];
        $json = (string) json_encode($expected, JSON_UNESCAPED_SLASHES); // ASCII only, escapeshellarg() can drop other characters

        $this->assertSame([
            'Rename oxidized.group to oxidized.maps.group:',
            "  lnms config:set oxidized.maps.group '$json'",
            '  lnms config:set oxidized.group',
        ], new CheckDeprecatedSettings()->validate()->getFix());

        // the suggested command must be accepted
        $this->artisan('config:set', ['setting' => 'oxidized.maps.group', 'value' => $json])->assertExitCode(0);
        $this->assertEquals($expected, LibrenmsConfig::get('oxidized.maps.group'));
    }

    public function testOldEmailAlertingIsOneMessage(): void
    {
        LibrenmsConfig::persist('alert.transports.mail', true);
        LibrenmsConfig::persist('alerts.email.enable', true);
        LibrenmsConfig::set('alert.default_only', true);
        LibrenmsConfig::set('alert.default_mail', 'noc@example.com');

        $result = new CheckDeprecatedSettings()->validate();

        $this->assertSame(['alert.transports.mail', 'alerts.email.enable'], $result->getList());
        $this->assertSame([
            'Switch from the old email alerting to Mail alert transports. The Contact Type of each transport sets who it emails.',
            '  1. In Alerts > Alert Transports, make sure you have a Mail transport for each of these Contact Types:',
            '    Specified Email: noc@example.com',
            '  2. In Alerts > Operations, add those transports to the operations your alert rules use.',
            '  3. Remove the old settings:',
            '    lnms config:set alert.transports.mail',
            '    lnms config:set alerts.email.enable',
        ], $result->getFix());
    }

    public function testOldEmailAlertingWithoutRecipientsIsOnlyRemoved(): void
    {
        LibrenmsConfig::set('alert.transports.mail', false);
        LibrenmsConfig::persist('alerts.email.enable', true);

        $this->assertSame([
            'Remove the old email alerting settings. They are not sending any emails:',
            '  lnms config:set alerts.email.enable',
        ], new CheckDeprecatedSettings()->validate()->getFix());
    }

    public function testOldAlertingAndDeviceDisplaySettings(): void
    {
        LibrenmsConfig::set('alert.transports.mail', false);
        LibrenmsConfig::set('alerts.email.default', 'noc@example.com');
        LibrenmsConfig::set('force_hostname_to_sysname', true);

        $this->assertSame(['force_hostname_to_sysname', 'alerts.email.default'], new CheckDeprecatedSettings()->validate()->getList());
    }

    public function testMailTransportsForEachEnabledContact(): void
    {
        LibrenmsConfig::set('alert.transports.mail', true);
        LibrenmsConfig::set('alert.default_only', false);
        LibrenmsConfig::set('alert.default_mail', 'noc@example.com');
        LibrenmsConfig::set('alert.default_copy', true);
        LibrenmsConfig::set('alert.syscontact', true);
        LibrenmsConfig::set('alert.users', true);
        LibrenmsConfig::set('alert.admins', false);
        LibrenmsConfig::set('alert.globals', true);

        $this->assertSame([
            '    Specified Email: noc@example.com',
            '    Device sysContact',
            '    Owner(s)',
            '    Role: Admin',
            '    Role: Global Read',
        ], array_slice(new CheckDeprecatedSettings()->validate()->getFix(), 2, 5));
    }

    public function testLegacyPortSettingsInConfigPhpAreReported(): void
    {
        $dir = sys_get_temp_dir() . '/librenms_deprecated_ports_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $originalInstallDir = (string) LibrenmsConfig::get('install_dir');

        try {
            file_put_contents("$dir/config.php", "<?php\n\$config['bad_if'][] = 'foo';\n\$config['rrdtool_tune'] = true;\n\$config['os']['ios']['bad_ifXEntry'][] = 'cisco2901';\n\$config['os']['ios']['ifname'] = true;\n");
            LibrenmsConfig::set('install_dir', $dir);
            LibrenmsConfig::set('bad_if', ['foo']);
            LibrenmsConfig::set('rrdtool_tune', true);
            LibrenmsConfig::set('os.ios.bad_ifXEntry', ['cisco2901']);
            LibrenmsConfig::set('os.ios.ifname', true);
            // Simulated local YAML key (not in config.php or DB) must not be duplicated here
            LibrenmsConfig::set('os.localos.bad_if', ['yaml-only']);

            $check = new CheckDeprecatedSettings;
            $this->assertTrue($check->enabled());

            $result = $check->validate();
            $this->assertSame(ValidationResult::WARNING, $result->getStatus());
            $this->assertSame(['bad_if', 'rrdtool_tune', 'os.ios.bad_ifXEntry', 'os.ios.ifname'], $result->getList());
            $this->assertSame([
                'Remove bad_if. ports.exclude.ifDescr has already replaced it:',
                "  Remove \$config['bad_if'] from config.php",
                'Remove rrdtool_tune. ports.rrd_tune has already replaced it:',
                "  Remove \$config['rrdtool_tune'] from config.php",
                'Remove os.ios.bad_ifXEntry. os.ios.ports.ifXTable.broken_hardware has already replaced it:',
                "  Remove \$config['os']['ios']['bad_ifXEntry'] from config.php",
                'Remove os.ios.ifname. os.ios.ports.label.source has already replaced it:',
                "  Remove \$config['os']['ios']['ifname'] from config.php",
            ], $result->getFix());
        } finally {
            LibrenmsConfig::set('install_dir', $originalInstallDir);
            LibrenmsConfig::forget(['bad_if', 'rrdtool_tune', 'os.ios.bad_ifXEntry', 'os.ios.ifname', 'os.localos']);
            @unlink("$dir/config.php");
            @rmdir($dir);
        }
    }
}
