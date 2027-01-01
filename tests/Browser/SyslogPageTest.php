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

    public function testTheLastPageSizeIsSavedWhenAnEarlierSaveIsSlow(): void
    {
        $user = $this->browserUser('admin');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->driver->manage()->deleteAllCookies();
            $browser->loginAs($user)
                ->visitRoute('syslog')
                ->waitFor('#syslog tbody .no-results');

            $browser->script(<<<'JS'
                window.saves = {started: 0, finished: 0};
                const request = Object.getPrototypeOf(new XMLHttpRequest()); // pace.js replaces XMLHttpRequest itself
                const send = request.send;
                request.send = function (body) {
                    if (! String(body).includes('pref=syslog_per_page')) {
                        return send.call(this, body);
                    }

                    window.saves.started++;
                    this.addEventListener('loadend', () => window.saves.finished++);
                    setTimeout(() => send.call(this, body), body.includes('value=100') ? 1000 : 0);
                };
                document.querySelector('.syslog-actionbar [data-action="100"]').click();
                JS);
            $browser->waitUntil('window.saves.started === 1');
            $browser->script('document.querySelector(\'.syslog-actionbar [data-action="250"]\').click()');
            $browser->waitUntil('window.saves.finished === 2');

            $this->assertSame(250, UserPref::getPref($user->fresh(), 'syslog_per_page'));
        });
    }

    public function testFailedPageSizeSaveShowsAnErrorAndCanBeRetried(): void
    {
        $user = $this->browserUser('admin');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->driver->manage()->deleteAllCookies();
            $browser->loginAs($user)
                ->visitRoute('syslog')
                ->waitFor('#syslog tbody .no-results');

            $browser->script(<<<'JS'
                let failed = false;
                $.ajaxPrefilter((options, original, xhr) => {
                    if (! failed && original.data?.pref === 'syslog_per_page') {
                        failed = true;
                        xhr.abort();
                    }
                });
                document.querySelector('.syslog-actionbar [data-action="500"]').click();
                JS);
            $browser->waitFor('.toast-error')->assertSeeIn('.toast-error', 'Request failed');

            foreach ([-1, 500] as $perPage) {
                $browser->script("document.querySelector('.syslog-actionbar [data-action=\"$perPage\"]').click()");
                $browser->waitUntil("$('#syslog').bootgrid('getRowCount') === $perPage");
            }
            $browser->waitUsing(5, 100, fn (): bool => UserPref::getPref($user->fresh(), 'syslog_per_page') === 500);
        });
    }

    public function testDateRangeIsSavedWhileAPageSizeSaveIsStuck(): void
    {
        $user = $this->browserUser('admin');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->driver->manage()->deleteAllCookies();
            $browser->loginAs($user)
                ->visitRoute('syslog')
                ->waitFor('#syslog tbody .no-results');

            $browser->script(<<<'JS'
                const request = Object.getPrototypeOf(new XMLHttpRequest()); // pace.js replaces XMLHttpRequest itself
                const send = request.send;
                request.send = function (body) {
                    if (! String(body).includes('pref=syslog_per_page')) {
                        send.call(this, body);
                    }
                };
                document.querySelector('.syslog-actionbar [data-action="100"]').click();
                document.querySelector('.syslog-range [x-data]').dateRangePicker.set('24h', 'now');
                JS);
            $browser->waitUntil("location.search.includes('from=-1d')", 10);

            $this->assertSame('-1d', UserPref::getPref($user->fresh(), 'syslog_from'));
        });
    }

    public function testApplyWithoutEditsKeepsTheSavedPreset(): void
    {
        $user = $this->browserUser('admin');
        UserPref::setPref($user, 'syslog_from', '-1d');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->driver->manage()->deleteAllCookies();
            $browser->loginAs($user)
                ->visitRoute('syslog')
                ->waitFor('#syslog tbody .no-results')
                ->script("[...document.querySelectorAll('.syslog-range button')].find((button) => button.textContent.trim() === 'Apply').click()");
            $browser->waitUntil("location.search.includes('from=')")
                ->assertQueryStringHas('from', '-1d');

            $this->assertSame('-1d', UserPref::getPref($user->fresh(), 'syslog_from'));
        });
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
