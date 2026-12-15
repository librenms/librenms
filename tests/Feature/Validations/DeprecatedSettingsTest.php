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
            'os' => [['match' => 'edgeos', 'value' => 'wireless']],
        ]);
        $expected = [
            'sysName' => [['regex' => '/^lon-sw/', 'value' => 'london']],
            'os' => [['match' => 'edgeos', 'value' => 'wireless']],
        ];
        $json = (string) json_encode($expected, JSON_UNESCAPED_SLASHES);

        $this->assertSame([
            'Rename oxidized.group to oxidized.maps.group:',
            "  lnms config:set oxidized.maps.group '$json'",
            '  lnms config:set oxidized.group',
        ], new CheckDeprecatedSettings()->validate()->getFix());

        // the suggested command must be accepted
        $this->artisan('config:set', ['setting' => 'oxidized.maps.group', 'value' => $json])->assertExitCode(0);
        $this->assertEquals($expected, LibrenmsConfig::get('oxidized.maps.group'));
    }

    public function testDefaultMailTransport(): void
    {
        LibrenmsConfig::set('alert.transports.mail', true);

        $result = new CheckDeprecatedSettings()->validate();

        $this->assertSame(['alert.transports.mail'], $result->getList());
        $this->assertContains("  Remove \$config['alert']['transports']['mail'] from config.php", $result->getFix());
    }

    public function testOldAlertingAndDeviceDisplaySettings(): void
    {
        LibrenmsConfig::set('alert.transports.mail', false);
        LibrenmsConfig::set('alerts.email.default', 'noc@example.com');
        LibrenmsConfig::set('force_hostname_to_sysname', true);

        $this->assertSame(['force_hostname_to_sysname', 'alerts.email.default'], new CheckDeprecatedSettings()->validate()->getList());
    }

    public function testMailRecipientsAreMovedBeforeOldAlertingSettingsAreRemoved(): void
    {
        LibrenmsConfig::set('alert.transports.mail', true);
        LibrenmsConfig::set('alerts.email.default', 'noc@example.com');

        $fix = new CheckDeprecatedSettings()->validate()->getFix();

        $this->assertLessThan(
            array_search("  Remove \$config['alerts']['email']['default'] from config.php", $fix, true),
            array_search('  ' . trans('validation.validations.configuration.CheckDeprecatedSettings.step_mail_recipients'), $fix, true),
        );
    }
}
