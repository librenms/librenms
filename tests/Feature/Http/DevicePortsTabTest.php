<?php

namespace LibreNMS\Tests\Feature\Http;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class DevicePortsTabTest extends TestCase
{
    use DatabaseTransactions;

    public function testEthernetErrorGraphsAreOfferedWhenTheModuleIsEnabled(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');
        LibrenmsConfig::set('poller_modules.ports-ethernet-stats', false);
        $disabled = Device::factory()->create();
        $enabled = Device::factory()->create();
        $enabled->setAttrib('poll_ports-ethernet-stats', true);

        $this->actingAs($admin)->get(route('device.ports', ['device' => $disabled->device_id]))
            ->assertOk()
            ->assertSee('type=errors', false)
            ->assertDontSee('type=etherlike', false);

        $this->actingAs($admin)->get(route('device.ports', ['device' => $enabled->device_id]))
            ->assertOk()
            ->assertSee('type=etherlike', false)
            ->assertSee('Ethernet Errors');
    }
}
