<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Browser;

use App\Models\UserPref;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use LibreNMS\Tests\DuskTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('browser')]
final class OxidizedPageTest extends DuskTestCase
{
    use DatabaseTruncation;
    /** @var list<string> */
    protected array $connectionsToTruncate = ['testing', 'testing_persistent'];

    /**
     * @throws \Throwable
     */
    public function testNodeListPageSizeSurvivesRefreshExceptAll(): void
    {
        $user = $this->browserUser('admin');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)->visitRoute('oxidized');
            $this->waitForPageSize($browser, 50);

            $browser->script('document.querySelector(\'#oxidized-nodes-header [data-action="500"]\').click()');
            $browser->waitUsing(5, 100, fn (): bool => UserPref::getPref($user->fresh(), 'oxidized_nodes_per_page') === 500)
                ->refresh();
            $this->waitForPageSize($browser, 500);

            $browser->script('document.querySelector(\'#oxidized-nodes-header [data-action="-1"]\').click()');
            $this->waitForPageSize($browser, -1);
            $browser->refresh();
            $this->waitForPageSize($browser, 500);
            $browser->assertSeeIn('#oxidized-nodes-header .dropdown-toggle .dropdown-text', '500');
        });
    }

    /**
     * @throws \Throwable
     */
    public function testLastPageSizeIsSavedWhenAnEarlierSaveIsSlow(): void
    {
        $user = $this->browserUser('admin');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)->visitRoute('oxidized');
            $this->waitForPageSize($browser, 50);

            $browser->script(<<<'JS'
                window.saves = {started: 0, finished: 0};
                axios.interceptors.request.use(async (config) => {
                    window.saves.started++;
                    await new Promise((resolve) => setTimeout(resolve, config.data.value === 100 ? 1000 : 0));

                    return config;
                });
                axios.interceptors.response.use((response) => {
                    window.saves.finished++;

                    return response;
                });
                document.querySelector('#oxidized-nodes-header [data-action="100"]').click();
                JS);
            $browser->waitUntil('window.saves.started === 1')
                ->script('document.querySelector(\'#oxidized-nodes-header [data-action="250"]\').click()');
            $browser->waitUntil('window.saves.finished === 2');

            $this->assertSame(250, UserPref::getPref($user->fresh(), 'oxidized_nodes_per_page'));
        });
    }

    /**
     * @throws \Throwable
     */
    public function testFailedPageSizeSaveShowsAnErrorAndCanBeRetried(): void
    {
        $user = $this->browserUser('admin');

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)->visitRoute('oxidized');
            $this->waitForPageSize($browser, 50);

            $browser->script(<<<'JS'
                const failSave = axios.interceptors.request.use(() => {
                    axios.interceptors.request.eject(failSave);

                    throw new Error('save failed');
                });
                document.querySelector('#oxidized-nodes-header [data-action="500"]').click();
                JS);
            $browser->waitFor('.toast-error')->assertSeeIn('.toast-error', 'Request failed');

            foreach ([-1, 500] as $perPage) {
                $browser->script("document.querySelector('#oxidized-nodes-header [data-action=\"$perPage\"]').click()");
                $this->waitForPageSize($browser, $perPage);
            }
            $browser->waitUsing(5, 100, fn (): bool => UserPref::getPref($user->fresh(), 'oxidized_nodes_per_page') === 500);
        });
    }

    private function waitForPageSize(Browser $browser, int $perPage): void
    {
        $browser->waitUntil("window.jQuery?.('#oxidized-nodes').data('.rs.jquery.bootgrid')?.rowCount === $perPage && document.querySelector('#oxidized-nodes tbody .no-results') !== null");
    }
}
