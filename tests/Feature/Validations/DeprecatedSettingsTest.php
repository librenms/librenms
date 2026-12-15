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
            '  2. Add those transports to the alert operations your alert rules use.',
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
            'Switch from the old email alerting to Mail alert transports. The Contact Type of each transport sets who it emails.',
            '  Remove the old settings:',
            '    lnms config:set alerts.email.enable',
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
}
