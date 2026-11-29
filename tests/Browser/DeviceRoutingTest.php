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
            $this->assertSame(['label' => 'Data present', 'button' => false], $rows['active']);
            $this->assertSame(['label' => null, 'button' => true], $rows['disabled']);
            $this->assertSame(['label' => 'No data', 'button' => false], $rows['empty']);
            $this->assertSame(['label' => '-', 'button' => false], $rows['no-context']);

            $browser->script(<<<'JS'
                window.confirm = () => false;
                const row = Array.from(document.querySelectorAll('#vrf-contexts tbody tr'))
                    .find(row => row.cells[1]?.innerText.trim() === 'active');
                row.cells[0].querySelector('input').click();
                JS);
            $browser->waitUntil("Array.from(document.querySelectorAll('#vrf-contexts tbody tr')).some(row => row.cells[1]?.innerText.trim() === 'active' && row.cells[5]?.querySelector('button'))");
            $this->assertSame(['label' => null, 'button' => true], $browser->script($state)[0]['active']);
        });
    }
}
