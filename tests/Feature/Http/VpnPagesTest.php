<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\User;
use App\Models\VpnTunnel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Permission;

final class VpnPagesTest extends TestCase
{
    use DatabaseTransactions;

    public function testDeviceTabShowsTunnelsWithoutRoutingPermission(): void
    {
        $device = Device::factory()->create();
        $user = $this->deviceViewer($device);

        $this->actingAs($user)
            ->get(route('device.overview', ['device' => $device]))
            ->assertOk()
            ->assertDontSee(route('device.vpn', ['device' => $device]));

        VpnTunnel::factory()->for($device)->create([
            'local_addr' => '192.168.1.1',
            'peer_addr' => '10.0.0.1',
            'tunnel_name' => 'SiteA-to-SiteB',
            'tunnel_status' => VpnTunnelStatus::Active,
        ]);

        $this->get(route('device.overview', ['device' => $device]))
            ->assertSee(route('device.vpn', ['device' => $device]))
            ->assertSee(route('vpn.tunnels'));

        $this->get(route('device.vpn', ['device' => $device]))
            ->assertOk()
            ->assertSee('SiteA-to-SiteB')
            ->assertSee('192.168.1.1')
            ->assertSee('10.0.0.1')
            ->assertSee('Active')
            ->assertDontSee('vpntunnel_bits');

        $this->get(route('device.vpn', ['device' => $device, 'graph' => 'bits']))
            ->assertOk()
            ->assertSee('vpntunnel_bits');

        $this->get(route('device.vpn', ['device' => Device::factory()->create()]))
            ->assertForbidden();
    }

    public function testTunnelsPageFiltersPermittedTunnelsByStatus(): void
    {
        $allowed = Device::factory()->create(['hostname' => 'vpn-gateway.local']);
        VpnTunnel::factory()->for($allowed)->create(['tunnel_name' => 'Up-Tunnel', 'tunnel_status' => VpnTunnelStatus::Active]);
        $down = VpnTunnel::factory()->for($allowed)->create(['tunnel_name' => null, 'peer_addr' => '192.0.2.77', 'tunnel_status' => VpnTunnelStatus::Down]);
        VpnTunnel::factory()->for(Device::factory())->create(['tunnel_name' => 'Denied-Tunnel', 'tunnel_status' => VpnTunnelStatus::Down]);

        $this->actingAs($this->deviceViewer($allowed))
            ->get(route('vpn.tunnels'))
            ->assertOk()
            ->assertSee('vpn-gateway.local')
            ->assertSee('Up-Tunnel')
            ->assertSee('192.0.2.77')
            ->assertDontSee('Denied-Tunnel')
            ->assertDontSee('vpntunnel_bits');

        $this->get(route('vpn.tunnels', ['status' => 'down', 'graph' => 'bits']))
            ->assertOk()
            ->assertDontSee('Up-Tunnel')
            ->assertSee('192.0.2.77')
            ->assertSee("type=vpntunnel_bits&amp;from=-1d&amp;id=$down->tunnel_id", false);

        $this->get(route('vpn.tunnels', ['status' => 'bogus']))
            ->assertRedirect();

        $this->actingAs(User::factory()->create(['enabled' => 1]))
            ->get(route('vpn.tunnels'))
            ->assertForbidden();
    }

    public function testOldIpsecTunnelsPageRedirectsToTheVpnTab(): void
    {
        $device = Device::factory()->create();
        $this->actingAs($this->deviceViewer($device));

        // relative to the requested page
        $this->get("/device/$device->device_id/routing/ipsec-tunnels")
            ->assertHeader('Location', '../vpn');
    }

    private function deviceViewer(Device $device): User
    {
        $user = User::factory()->create(['enabled' => 1]);
        $user->givePermissionTo(Permission::findOrCreate('device.view'));
        $user->devicesOwned()->attach($device->device_id);

        return $user;
    }
}
