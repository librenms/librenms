<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Validations;

use App\Facades\LibrenmsConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Configuration\CheckDeprecatedSettings;
use LibreNMS\Validations\Configuration\CheckRemovedSettings;

final class RemovedSettingsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testDisabledWithoutRemovedSettings(): void
    {
        $this->assertFalse(new CheckRemovedSettings()->enabled());
    }

    public function testMigratedPortSettingsInConfigPhpAreReportedAsUnused(): void
    {
        $dir = sys_get_temp_dir() . '/librenms_removed_ports_' . bin2hex(random_bytes(4));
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

            $this->assertFalse(new CheckDeprecatedSettings()->enabled());

            $check = new CheckRemovedSettings;
            $this->assertTrue($check->enabled());

            $result = $check->validate();
            $this->assertSame(ValidationResult::WARNING, $result->getStatus());
            $this->assertSame('Removed settings are configured. Their values were migrated, so these old settings are unused and should be removed.', $result->getMessage());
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
            File::deleteDirectory($dir);
        }
    }

    public function testMigratedPortSettingInDatabaseSuggestsConfigSetRemoval(): void
    {
        LibrenmsConfig::persist('bad_if', ['foo']);

        $result = new CheckRemovedSettings()->validate();

        $this->assertSame(['bad_if'], $result->getList());
        $this->assertSame([
            'Remove bad_if. ports.exclude.ifDescr has already replaced it:',
            '  lnms config:set bad_if',
        ], $result->getFix());
    }
}
