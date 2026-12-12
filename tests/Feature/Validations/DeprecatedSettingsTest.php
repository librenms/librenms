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
        LibrenmsConfig::set('alert.transports.mail', false);
        LibrenmsConfig::set('alerts.email.enable', false);

        $this->assertFalse(new CheckDeprecatedSettings()->enabled());
    }

    public function testRenamedSettingInDatabase(): void
    {
        LibrenmsConfig::persist('discovery_modules.toner', true);

        $result = new CheckDeprecatedSettings()->validate();

        $this->assertSame(ValidationResult::WARNING, $result->getStatus());
        $this->assertSame(['discovery_modules.toner => discovery_modules.printer-supplies'], $result->getList());
        $this->assertContains("lnms config:set discovery_modules.printer-supplies 'true'", $result->getFix());
        $this->assertContains('lnms config:set discovery_modules.toner', $result->getFix());
    }

    public function testRenamedToUndefinedSettingMovesInConfigPhp(): void
    {
        LibrenmsConfig::set('oxidized.group', ['hostname' => []]);

        $fix = new CheckDeprecatedSettings()->validate()->getFix();

        $this->assertSame(["Set \$config['oxidized']['maps']['group'] in config.php to the value of \$config['oxidized']['group']"], array_slice($fix, 1));
    }

    public function testRenamedToUndefinedSettingInDatabaseIsRemoved(): void
    {
        LibrenmsConfig::persist('oxidized.group', ['hostname' => []]);

        $this->assertContains('lnms config:set oxidized.group', new CheckDeprecatedSettings()->validate()->getFix());
    }

    public function testDefaultMailTransport(): void
    {
        LibrenmsConfig::set('alert.transports.mail', true);

        $result = new CheckDeprecatedSettings()->validate();

        $this->assertSame(['alert.transports.mail => Mail alert transport'], $result->getList());
        $this->assertContains("Remove \$config['alert']['transports']['mail'] from config.php", $result->getFix());
    }

    public function testOldAlertingAndDeviceDisplaySettings(): void
    {
        LibrenmsConfig::set('alerts.email.default', 'noc@example.com');
        LibrenmsConfig::set('force_hostname_to_sysname', true);

        $this->assertEqualsCanonicalizing([
            'force_hostname_to_sysname => device_display_default',
            'alerts.email.default => Mail alert transport',
        ], new CheckDeprecatedSettings()->validate()->getList());
    }
}
