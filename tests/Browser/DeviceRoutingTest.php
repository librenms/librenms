<?php

namespace LibreNMS\Tests\Browser;

use App\Models\BgpPeer;
use App\Models\Device;
use App\Models\Vrf;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use LibreNMS\Tests\DuskTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('browser')]
final class DeviceRoutingTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** @var list<string> */
    protected array $connectionsToTruncate = ['testing', 'testing_persistent'];

    public function testVrfMutationsCannotOverlap(): void
    {
        $user = $this->browserUser('admin');
        $device = Device::factory()->create();
        foreach (['first', 'second'] as $context) {
            Vrf::factory()->for($device)->create([
                'vrf_name' => $context,
                'context_name' => $context,
                'context_enabled' => false,
                'context_manual' => true,
                'vrf_manual' => true,
            ]);
            BgpPeer::factory()->for($device)->create(['context_name' => $context]);
        }

        $this->browse(function (Browser $browser) use ($user, $device): void {
            $browser->loginAs($user)->visitRoute('device.edit.routing', ['device' => $device->device_id])
                ->waitUntil("document.querySelectorAll('#vrf-contexts input[type=checkbox]').length === 2");
            $browser->script(<<<'JS'
                window.routing = Alpine.$data(document.querySelector('#vrf-contexts').closest('[x-data]'));
                window.requests = [];
                window.fetch = (url, options) => new Promise((resolve, reject) => {
                    window.requests.push({url, options, resolve, reject});
                });
                window.confirm = () => false;
                JS);

            foreach (['setEnabled', 'addContext', 'removeVrf', 'setContext'] as $method) {
                $browser->script(<<<JS
                    window.requests = [];
                    routing.newContext = 'new-context';
                    const first = routing.vrfs[0];
                    const second = routing.vrfs[1];
                    const actions = {
                        setEnabled: () => routing.setEnabled(first, {checked: true}),
                        addContext: () => routing.addContext(),
                        removeVrf: () => routing.removeVrf(first),
                        setContext: () => routing.setContext(first, {value: 'changed-context'}),
                    };
                    actions['$method']();
                    window.blockedToggle = {checked: true};
                    window.blockedContext = {value: 'blocked-context'};
                    routing.setEnabled(second, blockedToggle);
                    routing.addContext();
                    routing.removeVrf(second);
                    routing.setContext(second, blockedContext);
                    JS);
                $this->assertSame(1, $browser->script('return requests.length')[0], $method);
                $this->assertFalse($browser->script('return blockedToggle.checked')[0], $method);
                $this->assertSame('second', $browser->script('return blockedContext.value')[0], $method);
                $browser->waitUntil("Array.from(document.querySelectorAll('#vrf-contexts input, #vrf-contexts td:nth-child(2) button, form.form-inline button[type=submit]')).every(input => input.disabled)");

                $browser->script(<<<'JS'
                    const enabling = JSON.parse(requests[0].options.body).context_enabled === true;
                    requests[0].resolve({
                        ok: true,
                        json: async () => ({
                            ...(requests[0].options.method === 'PATCH' ? routing.vrfs[0] : {vrfs: [...routing.vrfs]}),
                            enabled: enabling || routing.vrfs[0].enabled,
                            data_contexts: [...routing.dataContexts],
                            cleanup_contexts: routing.cleanupContexts.filter(item => ! enabling || item.name !== 'first'),
                            message: 'Saved',
                        }),
                    });
                    JS);
                $browser->waitUntil("! routing.isPending('vrfs')")
                    ->waitUntil("Array.from(document.querySelectorAll('#vrf-contexts input')).every(input => ! input.disabled)");
            }

            $browser->script(<<<'JS'
                routing.setEnabled(routing.vrfs[0], {checked: false});
                requests[1].reject(new Error('Failed to save'));
                JS);
            $browser->waitUntil("! routing.isPending('vrfs')");
            $browser->script(<<<'JS'
                routing.setEnabled(routing.vrfs[1], {checked: true});
                requests[2].resolve({
                    ok: true,
                    json: async () => ({
                        ...routing.vrfs[1],
                        enabled: true,
                        data_contexts: [...routing.dataContexts],
                        cleanup_contexts: routing.cleanupContexts.filter(item => item.name !== 'second'),
                    }),
                });
                JS);
            $browser->waitUntil("! routing.isPending('vrfs')")
                ->waitUntil("Array.from(document.querySelectorAll('#vrf-contexts tbody tr')).some(row => row.cells[1]?.innerText.trim() === 'second' && row.cells[0]?.querySelector('input:checked') && ! row.cells[5]?.querySelector('button'))");
            $this->assertSame(3, $browser->script('return requests.length')[0]);
            $this->assertSame([], $browser->script('return routing.cleanupContexts')[0]);
        });
    }

    public function testCleanupButtonReplacesDataLabel(): void
    {
        $user = $this->browserUser('admin');
        $device = Device::factory()->create();
        foreach ([
            ['active', 'active', true, true],
            ['disabled', 'disabled', false, true],
            ['empty', 'empty', false, false],
            ['no-context', null, false, false],
        ] as [$name, $context, $enabled, $verified]) {
            Vrf::factory()->for($device)->create([
                'vrf_name' => $name, 'context_name' => $context,
                'context_enabled' => $enabled, 'context_verified' => $verified,
            ]);
        }
        foreach (['active', 'disabled'] as $context) {
            BgpPeer::factory()->for($device)->create(['context_name' => $context]);
        }

        $this->browse(function (Browser $browser) use ($user, $device): void {
            $browser->loginAs($user)->visitRoute('device.edit.routing', ['device' => $device->device_id])
                ->waitUntil("document.querySelectorAll('#vrf-contexts tbody tr').length >= 4")
                ->waitUntil("Array.from(document.querySelectorAll('#vrf-contexts tbody tr')).some(row => row.cells[1]?.innerText.trim() === 'disabled' && row.cells[5]?.querySelector('button'))");

            $state = <<<'JS'
                return Object.fromEntries(Array.from(document.querySelectorAll('#vrf-contexts tbody tr'))
                    .filter(row => row.cells.length === 6)
                    .map(row => {
                        const cell = row.cells[5], label = cell.querySelector('span');
                        return [row.cells[1].innerText.trim(), {
                            label: label && getComputedStyle(label).display !== 'none' ? label.textContent.trim() : null,
                            button: cell.querySelector('button') !== null,
                        }];
                    }));
                JS;
            $rows = $browser->script($state)[0];
            foreach ([
                'active' => ['Data present', false],
                'disabled' => [null, true],
                'empty' => ['No data', false],
                'no-context' => ['-', false],
            ] as $name => $expected) {
                $this->assertSame($expected, [$rows[$name]['label'], $rows[$name]['button']]);
            }

            $browser->script(<<<'JS'
                window.confirm = () => false;
                const row = Array.from(document.querySelectorAll('#vrf-contexts tbody tr'))
                    .find(row => row.cells[1]?.innerText.trim() === 'active');
                row.cells[0].querySelector('input').click();
                JS);
            $browser->waitUntil("Array.from(document.querySelectorAll('#vrf-contexts tbody tr')).some(row => row.cells[1]?.innerText.trim() === 'active' && row.cells[5]?.querySelector('button'))");
            $active = $browser->script($state)[0]['active'];
            $this->assertSame([null, true], [$active['label'], $active['button']]);
        });
    }
}
