<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Browser;

use App\Models\UserPref;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use LibreNMS\Tests\DuskTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('browser')]
final class NetworkSearchPageTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** @var list<string> */
    protected array $connectionsToTruncate = ['testing', 'testing_persistent'];

    public function testEachHistoryEntryKeepsItsPageSize(): void
    {
        $user = $this->browserUser('admin');
        UserPref::setPref($user, 'network_search_per_page', 50);

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visitRoute('search')
                ->waitUntil("document.querySelector('#per-page').value === '50'")
                ->type('q', '10.72.9.1')
                ->keys('input[name=q]', '{enter}')
                ->waitUntil("location.search.includes('per_page=50')");

            $browser->script("const select = document.querySelector('#per-page'); select.value = '100'; select.dispatchEvent(new Event('change'));");
            $browser->waitUntil("location.search.includes('per_page=100')");

            $this->assertPageSizeAfter($browser, 'back', '50', '?q=10.72.9.1');
            $this->assertPageSizeAfter($browser, 'back', '50', '');
            $this->assertPageSizeAfter($browser, 'forward', '50', '?q=10.72.9.1');
            $this->assertPageSizeAfter($browser, 'forward', '100', '?q=10.72.9.1');

            // a refreshed page starts with the new preference
            $browser->refresh()
                ->waitUntil("document.querySelector('#per-page')?.value === '100'");
            $this->assertPageSizeAfter($browser, 'back', '50', '?q=10.72.9.1');
            $this->assertPageSizeAfter($browser, 'back', '50', '');

            $browser->type('q', '10.72.9.2')
                ->keys('input[name=q]', '{enter}')
                ->waitUntil("location.search.includes('per_page=50')");

            // a new visit has the last choice
            $browser->visitRoute('preferences.index')
                ->visitRoute('search')
                ->waitUntil("document.querySelector('#per-page').value === '100'");
        });
    }

    private function assertPageSizeAfter(Browser $browser, string $direction, string $size, string $search): void
    {
        $browser->script("history.$direction()");
        $browser->pause(500);

        [$actual] = $browser->script("return [location.search.split('&')[0], document.querySelector('#per-page').value]");
        $this->assertSame([$search, $size], $actual, "after going $direction");
    }
}
