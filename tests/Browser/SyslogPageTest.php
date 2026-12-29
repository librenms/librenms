<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Browser;

use App\Models\User;
use App\Models\UserPref;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Laravel\Dusk\Browser;
use LibreNMS\Tests\DuskTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('browser')]
final class SyslogPageTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const string BROWSER_TIMEZONE = 'Pacific/Kiritimati';

    /** @var list<string> */
    protected array $connectionsToTruncate = ['testing', 'testing_persistent'];

    public function testTodayUsesTheBrowserTimezoneWhenTheSessionHasNone(): void
    {
        $user = $this->browserUser('admin');
        UserPref::forgetPref($user, 'timezone');

        $this->assertTodayStartsAtMidnightIn(self::BROWSER_TIMEZONE, $user);
    }

    public function testTodayUsesTheTimezoneOfTheUser(): void
    {
        $this->assertTodayStartsAtMidnightIn('UTC', $this->browserUser('admin'));
    }

    private function assertTodayStartsAtMidnightIn(string $timezone, User $user): void
    {
        UserPref::setPref($user, 'syslog_from', 'today');

        $this->browse(function (Browser $browser) use ($timezone, $user): void {
            $browser->driver->manage()->deleteAllCookies(); // the session keeps the timezone
            $devTools = new ChromeDevToolsDriver($browser->driver);
            $devTools->execute('Emulation.setTimezoneOverride', ['timezoneId' => self::BROWSER_TIMEZONE]);
            // the page reloads once the session has the timezone, test what it does until then
            $devTools->execute('Network.enable');
            $devTools->execute('Network.setBlockedURLs', ['urls' => ['*' . route('ajax.set-timezone', absolute: false) . '*']]);

            $browser->loginAs($user)
                ->visitRoute('syslog')
                ->waitFor('#syslog tbody .no-results');

            $browser->script(<<<'JS'
                $.ajaxPrefilter(options => {
                    if (options.url === document.querySelector('#syslog').dataset.url) {
                        window.syslogFrom = new URLSearchParams(options.data).get('from');
                    }
                });
                $('#syslog').bootgrid('reload');
                JS);
            $browser->waitUntil('window.syslogFrom !== undefined');

            $midnight = Carbon::now($timezone)->startOfDay();
            $this->assertSame((string) $midnight->timestamp, $browser->script('return window.syslogFrom')[0]);
            $this->assertSame($midnight->toDateString(), $browser->value('.syslog-range input[type=date]'));
            $this->assertSame('', $browser->value('.syslog-range input[type=time]'));
        });
    }
}
